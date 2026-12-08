<?php

namespace Web\App;


use const PHP_BINARY;
use function assert;
use function file_put_contents;
use function glob;
use function is_dir;
use function is_link;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function touch;
use function unlink;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


return new Test(
   description: 'Files judges a name by the disk as it is: one swapped by another process is refused out of the jail, served at its new target inside it',
   test: function () {
      // ! A jail and an outside folder of their own, made and removed by this spec
      $jail = __DIR__ . '/swap';
      $outside = __DIR__ . '/swap-outside';
      $Files = new class ('swap', precompressed: true) extends Files {
         public string $base {
            get => __DIR__ . '/swap/';
         }
      };
      // @ Change the disk from another process — PHP drops its own realpath
      //   cache when this process unlinks or links, not when another does
      $change = static function (string $code) use ($jail, $outside): void {
         $Process = proc_open([PHP_BINARY, '-r', $code, '--', $jail, $outside], [], $pipes);
         if ($Process !== false) {
            proc_close($Process);
         }
      };
      $serve = static function (string $name) use ($Files): false|Response {
         $Response = new Response;

         return $Files->serve($name, $Response, 'no-cache');
      };
      // ! Only the two folders of this spec, one level of subfolders
      $clean = static function () use ($jail, $outside): void {
         foreach ([$jail, $outside] as $folder) {
            foreach ((array) glob("{$folder}/*") as $entry) {
               $entry = (string) $entry;
               if (is_link($entry) === false && is_dir($entry) === true) {
                  foreach ((array) glob("{$entry}/*") as $file) {
                     unlink((string) $file);
                  }
                  rmdir($entry);

                  continue;
               }
               unlink($entry);
            }
            if (is_dir($folder) === true) {
               rmdir($folder);
            }
         }
      };

      $clean();
      try {
         mkdir($jail);
         mkdir("{$jail}/sub");
         mkdir($outside);
         file_put_contents("{$jail}/app.css", '/* jail */');
         file_put_contents("{$jail}/app.css.br", 'brotli');
         touch("{$jail}/app.css", 1700000000);
         touch("{$jail}/app.css.br", 1700000000);
         file_put_contents("{$jail}/config.php", '<?php $secret = 1;');
         file_put_contents("{$jail}/sub/a.css", '/* sub */');
         file_put_contents("{$outside}/secret.css", '/* outside */');
         file_put_contents("{$outside}/a.css", '/* outside a */');
         file_put_contents("{$jail}/main.css", '/* main */');
         file_put_contents("{$jail}/b.css", '/* b */');
         file_put_contents("{$jail}/c.css", '/* c */');
         file_put_contents("{$jail}/moved.css", '/* moved */');
         mkdir("{$jail}/lib");
         mkdir("{$jail}/lib2");
         file_put_contents("{$jail}/lib/x.css", '/* lib */');
         file_put_contents("{$jail}/lib2/x.css", '/* lib2 */');

         // @ 1: served once — the resolutions are cached by PHP from here on
         $App = $serve('app.css');
         $Sub = $serve('sub/a.css');
         $Main = $serve('main.css');
         $Lib = $serve('lib/x.css');
         yield assert(
            assertion: $App !== false && $App->Body->raw === '/* jail */'
               && $App->Header->get('Vary') === 'Accept-Encoding'
               && $Sub !== false && $Sub->Body->raw === '/* sub */'
               && $Main !== false && $Main->Body->raw === '/* main */'
               && $Lib !== false && $Lib->Body->raw === '/* lib */',
            description: 'The files and the files of subfolders are served; the usable sidecar makes the file vary'
         );

         // @ 2: elsewhere, the sidecar becomes a symlink out of the jail
         $change('unlink("{$argv[1]}/app.css.br"); symlink("{$argv[2]}/secret.css", "{$argv[1]}/app.css.br");');
         $App = $serve('app.css');
         yield assert(
            assertion: $App !== false && $App->Body->raw === '/* jail */' && $App->Header->get('Vary') === '',
            description: 'A sidecar swapped for a symlink out of the jail is refused'
         );

         // @ 3: elsewhere, the file becomes a symlink to a PHP source of the jail
         $change('unlink("{$argv[1]}/app.css"); symlink("{$argv[1]}/config.php", "{$argv[1]}/app.css");');
         yield assert(
            assertion: $serve('app.css') === false,
            description: 'A file swapped for a symlink to a PHP source is refused'
         );

         // @ 4: served again — PHP caches its resolution afresh — then,
         //   elsewhere, the subfolder becomes a symlink out of the jail: an
         //   ancestor PHP caches apart from the name
         $Sub = $serve('sub/a.css');
         $change('rename("{$argv[1]}/sub", "{$argv[1]}/sub-old"); symlink($argv[2], "{$argv[1]}/sub");');
         yield assert(
            assertion: $Sub !== false && $Sub->Body->raw === '/* sub */' && $serve('sub/a.css') === false,
            description: 'A name under a folder swapped for a symlink out of the jail is refused'
         );

         // @ 5: served again — the retry of step 4 dropped PHP's cache — then,
         //   elsewhere, the file becomes a symlink to another file of the jail
         $Old = $serve('main.css');
         $change('unlink("{$argv[1]}/main.css"); symlink("{$argv[1]}/b.css", "{$argv[1]}/main.css");');
         $Main = $serve('main.css');
         yield assert(
            assertion: $Old !== false && $Old->Body->raw === '/* main */'
               && $Main !== false && $Main->Body->raw === '/* b */',
            description: 'A file swapped for a symlink in the jail is served at its target at once'
         );

         // @ 6: elsewhere, that symlink is pointed at a third file of the jail
         $change('unlink("{$argv[1]}/main.css"); symlink("{$argv[1]}/c.css", "{$argv[1]}/main.css");');
         $Main = $serve('main.css');
         yield assert(
            assertion: $Main !== false && $Main->Body->raw === '/* c */',
            description: 'A symlink of the jail pointed elsewhere is served at its new target at once'
         );

         // @ 7: served again, then, elsewhere, a subfolder becomes a symlink
         //   to another folder of the jail
         $Old = $serve('lib/x.css');
         $change('rename("{$argv[1]}/lib", "{$argv[1]}/lib-old"); symlink("{$argv[1]}/lib2", "{$argv[1]}/lib");');
         $Lib = $serve('lib/x.css');
         yield assert(
            assertion: $Old !== false && $Old->Body->raw === '/* lib */'
               && $Lib !== false && $Lib->Body->raw === '/* lib2 */',
            description: 'A name under a folder swapped for a symlink in the jail is served at its new target at once'
         );

         // @ 8: served — its own lstat() is the last one PHP keeps — then,
         //   elsewhere, the file is moved out of the jail and linked back
         $Moved = $serve('moved.css');
         $change('rename("{$argv[1]}/moved.css", "{$argv[2]}/moved.css"); symlink("{$argv[2]}/moved.css", "{$argv[1]}/moved.css");');
         yield assert(
            assertion: $Moved !== false && $Moved->Body->raw === '/* moved */' && $serve('moved.css') === false,
            description: 'A file moved out of the jail and linked back under its name is refused'
         );
      }
      finally {
         $clean();
      }
   }
);
