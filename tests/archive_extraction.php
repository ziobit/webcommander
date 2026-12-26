<?php
declare(strict_types=1);

/*
 * Run: php tests/archive_extraction.php [path/to/webcommander.php] [--large]
 * CLI with ZipArchive, PharData and local sockets. --large creates and
 * extracts stored 2+ GiB ZIP and deflated ZIP64 (>4 GiB) files in isolation;
 * allow at least 7 GiB free disk and a few minutes.
 */

function test_check(bool $condition, string $message): void {
  if (!$condition) {
    throw new RuntimeException($message);
  }
}

function test_remove_tree(string $path): void {
  if (!is_link($path) && is_dir($path)) {
    foreach (scandir($path) as $name) {
      if ($name !== '.' && $name !== '..') {
        test_remove_tree($path . DIRECTORY_SEPARATOR . $name);
      }
    }
    rmdir($path);
  } elseif (is_link($path) || file_exists($path)) {
    unlink($path);
  }
}

function test_http(string $url, array $data, string &$cookie): array {
  $headers = "User-Agent: WebCommanderMetadataRegression/1.0\r\n";
  if ($cookie !== '') {
    $headers .= 'Cookie: ' . $cookie . "\r\n";
  }
  $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
  $context = stream_context_create(['http' => [
    'method' => 'POST',
    'header' => $headers,
    'content' => http_build_query($data),
    'ignore_errors' => true,
    'timeout' => 240
  ]]);
  $body = file_get_contents($url, false, $context);
  test_check($body !== false, 'HTTP request failed.');
  $status = 0;
  foreach ($http_response_header as $header) {
    if (preg_match('/^HTTP\/\S+ (\d+)/', $header, $match)) {
      $status = (int)$match[1];
    } elseif (preg_match('/^Set-Cookie:\s*(WEBCOMMANDERSESSID=[^;]+)/i', $header, $match)) {
      $cookie = $match[1];
    }
  }
  return [$status, $body];
}

function test_api(string $action, array $data = []): array {
  global $url, $cookie, $csrf;
  [$status, $body] = test_http($url . '?action=' . rawurlencode($action), $data + ['csrf' => $csrf], $cookie);
  $result = json_decode($body, true);
  test_check(is_array($result) && isset($result['success']), 'Invalid JSON response for ' . $action);
  return [$status, $result];
}

function test_case(string $name, callable $callback): void {
  global $passed, $failed;
  try {
    $callback();
    $passed++;
    echo 'PASS ' . $name . "\n";
  } catch (Throwable $error) {
    $failed++;
    fwrite(STDERR, 'FAIL ' . $name . ': ' . $error->getMessage() . "\n");
  }
}

function test_zip(string $path, array $entries): void {
  $zip = new ZipArchive();
  test_check($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'ZIP create failed');
  foreach ($entries as $name => $contents) {
    test_check($zip->addFromString($name, $contents), 'ZIP entry create failed');
  }
  test_check($zip->close(), 'ZIP close failed');
}

function test_extract(string $file, string $destination = 'out', string $collision = 'overwrite'): array {
  return test_api('archive_extract', ['path' => $file, 'destination' => $destination, 'collision' => $collision]);
}

function test_success(array $response, int $count): void {
  test_check($response[0] === 200 && $response[1]['success'] && $response[1]['count'] === $count, 'Extraction failed: ' . json_encode($response));
}

$passed = $failed = 0;
$process = null;
$base = sys_get_temp_dir() . '/webcommander-archive-' . bin2hex(random_bytes(8));
try {
  $source = $argv[1] ?? dirname(__DIR__) . '/webcommander.php';
  test_check(class_exists('ZipArchive') && class_exists('PharData'), 'ZIP and Phar extensions required');
  test_check(is_file($source), 'WebCommander source not found');
  mkdir($base, 0700);
  $root = $base . '/root';
  $outside = $base . '/outside';
  mkdir($root); mkdir($outside); mkdir($base . '/sessions', 0700);
  mkdir($root . '/out');
  copy($source, $root . '/webcommander.php');
  $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
  test_check($socket !== false, 'Cannot reserve a localhost port: ' . $error);
  $address = stream_socket_get_name($socket, false);
  fclose($socket);
  $url = 'http://' . $address . '/webcommander.php';
  $command = [PHP_BINARY];
  if (php_ini_loaded_file() !== false) {
    $command[] = '-c';
    $command[] = php_ini_loaded_file();
  }
  array_push($command, '-d', 'session.save_path=' . $base . '/sessions', '-S', $address, '-t', $root);
  $process = proc_open($command, [
    0 => ['pipe', 'r'],
    1 => ['file', $base . '/server.log', 'a'],
    2 => ['file', $base . '/server.log', 'a']
  ], $pipes);
  test_check(is_resource($process), 'Cannot start the PHP test server.');
  fclose($pipes[0]);
  $ready = false;
  for ($attempt = 0; $attempt < 100; $attempt++) {
    $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.05);
    if ($connection !== false) {
      fclose($connection);
      $ready = true;
      break;
    }
    test_check(proc_get_status($process)['running'], 'PHP server exited: ' . file_get_contents($base . '/server.log'));
    usleep(50000);
  }
  test_check($ready, 'PHP server did not start.');
  $cookie = '';
  $password = bin2hex(random_bytes(16));
  [$status, $html] = test_http($url, [
    'auth_action' => 'setup', 'password' => $password, 'confirm_password' => $password
  ], $cookie);
  test_check($status === 200 && preg_match('/csrf:\s*"([a-f0-9]{64})"/', $html, $match) === 1, 'Setup did not produce an authenticated CSRF token.');
  $csrf = $match[1];

  test_case('ZIP extracts regular files and preserves collision modes', function () use ($root): void {
    test_zip($root . '/small.zip', ['nested/a.txt' => 'one', 'empty.txt' => '']);
    test_success(test_extract('small.zip'), 2);
    test_check(file_get_contents($root . '/out/nested/a.txt') === 'one', 'Missing ZIP contents');
    test_check(filesize($root . '/out/empty.txt') === 0, 'Empty file not extracted');
    file_put_contents($root . '/out/nested/a.txt', 'keep');
    test_success(test_extract('small.zip', 'out', 'skip'), 0);
    test_check(file_get_contents($root . '/out/nested/a.txt') === 'keep', 'Skip changed existing file');
    test_success(test_extract('small.zip', 'out', 'rename'), 2);
    test_check(file_get_contents($root . '/out/nested/a (1).txt') === 'one', 'Rename not respected');
    test_success(test_extract('small.zip'), 2);
    test_check(file_get_contents($root . '/out/nested/a.txt') === 'one', 'Overwrite not respected');
  });

  test_case('Traversal and symlink ancestors cannot write outside root', function () use ($root, $outside): void {
    test_zip($root . '/traversal.zip', ['safe.txt' => 'safe', '../outside/oops.txt' => 'no']);
    $result = test_extract('traversal.zip');
    test_check(!$result[1]['success'] && !file_exists($root . '/out/safe.txt'), 'Traversal not rejected before writing');
    symlink($outside, $root . '/out/link');
    test_zip($root . '/link.zip', ['link/new/sub.txt' => 'no']);
    $result = test_extract('link.zip');
    test_check(!$result[1]['success'] && !file_exists($outside . '/new'), 'Created an outside directory through a symlink');
  });

  test_case('Archive source and application cannot be overwritten', function () use ($root): void {
    test_zip($root . '/self.zip', ['self.zip' => 'bad']);
    $hash = hash_file('sha256', $root . '/self.zip');
    $result = test_extract('self.zip', '');
    test_check(!$result[1]['success'] && hash_file('sha256', $root . '/self.zip') === $hash, 'Source archive was changed');
    test_zip($root . '/protected.zip', ['webcommander.php' => 'bad']);
    $hash = hash_file('sha256', $root . '/webcommander.php');
    $result = test_extract('protected.zip', '');
    test_check(!$result[1]['success'] && hash_file('sha256', $root . '/webcommander.php') === $hash, 'Application was changed');
  });

  test_case('Corrupt ZIP cannot replace an existing output', function () use ($root): void {
    $zip = new ZipArchive();
    test_check($zip->open($root . '/corrupt.zip', ZipArchive::CREATE) === true, 'ZIP create failed');
    $zip->addFromString('existing.txt', 'original-archive-payload');
    $zip->setCompressionName('existing.txt', ZipArchive::CM_STORE);
    $zip->close();
    $bytes = file_get_contents($root . '/corrupt.zip');
    $bytes = str_replace('original-archive-payload', 'damaged!-archive-payload', $bytes);
    file_put_contents($root . '/corrupt.zip', $bytes);
    file_put_contents($root . '/out/existing.txt', 'keep original');
    $result = test_extract('corrupt.zip');
    test_check(!$result[1]['success'], 'Corrupt content accepted');
    test_check(file_get_contents($root . '/out/existing.txt') === 'keep original', 'Existing output lost');
    test_check(glob($root . '/out/.webcommander-extract-*') === [], 'Temporary file not removed');
  });

  test_case('TAR and TGZ still extract', function () use ($root): void {
    $tar = new PharData($root . '/small.tar');
    $tar->addFromString('tar.txt', 'tar contents');
    $gz = $tar->compress(Phar::GZ);
    unset($gz, $tar);
    foreach (['small.tar', 'small.tar.gz'] as $archive) {
      test_success(test_extract($archive), 1);
      test_check(file_get_contents($root . '/out/tar.txt') === 'tar contents', 'Missing TAR contents');
    }
  });

  if (in_array('--large', $argv, true)) {
    test_check(PHP_INT_SIZE >= 8, 'Large archive test needs 64-bit PHP');
    foreach ([[2147483648 + 1048576, ZipArchive::CM_STORE, 'stored'], [4294967296 + 1048576, ZipArchive::CM_DEFLATE, 'zip64']] as $fixture) {
      [$size, $method, $name] = $fixture;
      test_case($name . ' extraction of ' . $size . ' bytes through HTTP', function () use ($root, $size, $method, $name): void {
        $source = $root . '/large-source.bin';
        $archive = $root . '/' . $name . '.zip';
        $destination = $root . '/out/large.bin';
        try {
          $fp = fopen($source, 'wb');
          test_check($fp !== false && ftruncate($fp, $size), 'Cannot make large fixture');
          fwrite($fp, 'beginning');
          fseek($fp, $size - 3);
          fwrite($fp, 'end');
          fclose($fp);
          $zip = new ZipArchive();
          test_check($zip->open($archive, ZipArchive::CREATE) === true, 'Cannot create large ZIP');
          test_check($zip->addFile($source, 'large.bin') && $zip->setCompressionName('large.bin', $method), 'Cannot add large entry');
          test_check($zip->close(), 'Cannot close large ZIP');
          if ($method === ZipArchive::CM_STORE) {
            test_check(filesize($archive) > 2147483648, 'Expected real 2+ GiB ZIP file');
          }
          test_success(test_extract($name . '.zip'), 1);
          clearstatcache(true, $destination);
          test_check(filesize($destination) === $size && hash_file('sha256', $destination) === hash_file('sha256', $source), 'Large output size or content mismatch');
        } finally {
          foreach ([$source, $archive, $destination] as $file) if (is_file($file)) unlink($file);
        }
      });
    }
  }
} finally {
  if (is_resource($process)) {
    proc_terminate($process);
    proc_close($process);
  }
  if (is_dir($base)) test_remove_tree($base);
}
echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
