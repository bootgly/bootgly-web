<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Web\App;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const SIGINT;
use const SIGKILL;
use function assert;
use function bin2hex;
use function dirname;
use function explode;
use function fclose;
use function file_put_contents;
use function fwrite;
use function getmypid;
use function hrtime;
use function is_dir;
use function is_resource;
use function mkdir;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rmdir;
use function str_contains;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use function usleep;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use Bootgly\ACI\Tests\Suite\Test;


/**
 * Boots a real `Web\App` in `Modes::Foreground` (where `HTTP_Server_CLI::wire()`
 * performs speculative Router warm-up — skipped in `Modes::Test`) and proves
 * that the default `Views::$layout` (`layouts/main`) wraps every response
 * without requiring `@extends` or an explicit `layout:` argument.
 */
return new Test(
   description: 'It should preserve Web\\App default View layout across live Foreground worker warm-up',
   test: function () {
      $root = sys_get_temp_dir() . '/bootgly-web-live-layout-' . getmypid() . '-' . bin2hex(random_bytes(4));
      mkdir("{$root}/views/layouts", 0700, true);
      mkdir("{$root}/router/routes", 0700, true);
      mkdir("{$root}/storage", 0700, true);

      file_put_contents("{$root}/views/layouts/main.template.php", '<html><body><nav>menu</nav>@yield content;</body></html>');
      file_put_contents("{$root}/views/home.template.php", '<main>ok</main>');
      file_put_contents("{$root}/router/router.index.php", "<?php return ['Home'];\n");
      file_put_contents("{$root}/router/routes/Home.routes.php", <<<'PHP'
<?php
return static function ($Request, $Response, $Router): Generator {
   yield $Router->route('/', static fn ($Request, $Response) => $Response->View->render('home'), GET);
};
PHP);

      $frameworkAutoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $webAutoboot = dirname(__DIR__, 3) . '/autoboot.php';

      $script = "{$root}/server.php";
      file_put_contents($script, <<<PHP
<?php
\$port = (int) \$argv[1];
\$storage = \$argv[2];
\$_SERVER['SCRIPT_FILENAME'] = '';
define('BOOTGLY_STORAGE_BASE', \$storage);
require '{$frameworkAutoboot}';
require '{$webAutoboot}';

use Bootgly\\API\\Endpoints\\Server\\Modes;
use Bootgly\\API\\Projects\\Project;
use Web\\App;
use Web\\App\\Configs;

define('BOOTGLY_PROJECT', new Project(
   name: 'LiveLayout',
   boot: static function (): void {},
   exportable: false
));

\$App = new App(Mode: Modes::Foreground);
\$App->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 1));
\$App->load('{$root}/router')->start();
PHP);

      $Clean = static function (string $dir): void {
         if (is_dir($dir) === false) {
            return;
         }
         $Iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
         );
         foreach ($Iterator as $Entry) {
            $Entry->isDir() ? @rmdir($Entry->getPathname()) : @unlink($Entry->getPathname());
         }
         @rmdir($dir);
      };

      $Socket = @stream_socket_server('tcp://127.0.0.1:0');
      $port = 0;
      if (is_resource($Socket)) {
         $name = (string) stream_socket_get_name($Socket, false);
         fclose($Socket);
         $colon = strrpos($name, ':');
         $port = $colon === false ? 0 : (int) substr($name, $colon + 1);
      }

      $Process = null;
      $Pipes = [];
      $bodies = [];
      $statusesOk = true;

      try {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $script, (string) $port, "{$root}/storage"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes,
            $root,
            null
         );

         $deadline = hrtime(true) + 8_000_000_000;
         while (is_resource($Process) && hrtime(true) < $deadline) {
            $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.2);
            if (is_resource($Probe)) {
               fclose($Probe);
               break;
            }
            $status = proc_get_status($Process);
            if ($status['running'] === false) {
               break;
            }
            usleep(50_000);
         }

         for ($i = 0; $i < 3; $i++) {
            $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
            if (is_resource($Client) === false) {
               $statusesOk = false;
               $bodies[] = '';
               continue;
            }
            stream_set_timeout($Client, 3);
            fwrite($Client, "GET / HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
            $raw = (string) stream_get_contents($Client);
            fclose($Client);
            $parts = explode("\r\n\r\n", $raw, 2);
            if (str_contains($parts[0], '200 OK') === false) {
               $statusesOk = false;
            }
            $bodies[] = trim($parts[1] ?? '');
         }

         $expected = '<html><body><nav>menu</nav><main>ok</main></body></html>';

         yield assert(
            assertion: $statusesOk
               && $bodies === [$expected, $expected, $expected],
            description: 'Live Foreground Web\\App renders all 3 requests wrapped by the default layouts/main template'
         );
      }
      finally {
         if (is_resource($Process)) {
            @proc_terminate($Process, SIGINT);
            $deadline = hrtime(true) + 3_000_000_000;
            while (hrtime(true) < $deadline) {
               $status = proc_get_status($Process);
               if ($status['running'] === false) {
                  break;
               }
               usleep(30_000);
            }
            $status = proc_get_status($Process);
            if ($status['running']) {
               @proc_terminate($Process, SIGKILL);
            }
         }
         foreach ($Pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         if (is_resource($Process)) {
            @proc_close($Process);
         }
         $Clean($root);
      }
   }
);
