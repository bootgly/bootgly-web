<?php

namespace Web\App;


use const PHP_BINARY;
use function assert;
use function file_put_contents;
use function filemtime;
use function glob;
use function is_dir;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function touch;
use function unlink;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


return new Test(
   description: 'Files judges a sidecar on fresh stats, not on a stat PHP cached for the file',
   test: function () {
      // ! A jail of its own, made and removed by this spec
      $jail = __DIR__ . '/statcache';
      $Files = new class ('statcache', precompressed: true) extends Files {
         public string $base {
            get => __DIR__ . '/statcache/';
         }
      };
      // @ Change the disk from another process — PHP's stat cache does not
      //   see that, unlike a change this process makes itself
      $change = static function (string $code) use ($jail): void {
         $Process = proc_open([PHP_BINARY, '-r', $code, '--', "{$jail}/app.css"], [], $pipes);
         if ($Process !== false) {
            proc_close($Process);
         }
      };
      $serve = static function () use ($Files): Response {
         $Response = new Response;
         $Files->serve('app.css', $Response, 'no-cache');

         return $Response;
      };

      if (is_dir($jail) === false) {
         mkdir($jail);
      }
      // ! Files an interrupted run left behind go first
      foreach ((array) glob("{$jail}/*") as $file) {
         unlink((string) $file);
      }
      try {
         // @ 1: the file alone
         file_put_contents("{$jail}/app.css", '/* v1 */');
         touch("{$jail}/app.css", 1700000000);
         $Response = $serve();
         yield assert(
            assertion: $Response->Body->raw === '/* v1 */' && $Response->Header->get('Vary') === '',
            description: 'A file without a sidecar is sent raw, varying on nothing'
         );

         // @ 2: the application stats the file (a cache-busting `?v=` helper,
         //   say) — PHP caches that stat — then, elsewhere, the file is
         //   replaced by a newer one and a sidecar older than that appears:
         //   the sidecar is stale
         filemtime("{$jail}/app.css");
         $change('file_put_contents("{$argv[1]}.next", "/* v2 */"); touch("{$argv[1]}.next", 1700000020); rename("{$argv[1]}.next", $argv[1]); file_put_contents("{$argv[1]}.br", "brotli"); touch("{$argv[1]}.br", 1700000015);');
         $Response = $serve();
         yield assert(
            assertion: $Response->Body->raw === '/* v2 */' && $Response->Header->get('Vary') === '',
            description: 'A sidecar older than the replaced file is stale, though PHP cached a stat of the old file'
         );

         // @ 3: elsewhere, the sidecar is regenerated as new as the file
         $change('touch("{$argv[1]}.br", 1700000020);');
         $Response = $serve();
         yield assert(
            assertion: $Response->Body->raw === '/* v2 */' && $Response->Header->get('Vary') === 'Accept-Encoding',
            description: 'A sidecar as new as the file is usable: the raw answer varies on Accept-Encoding'
         );
      }
      finally {
         foreach ((array) glob("{$jail}/*") as $file) {
            unlink((string) $file);
         }
         rmdir($jail);
      }
   }
);
