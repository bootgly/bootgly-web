<?php

namespace Web\App;


use const PHP_BINARY;
use function assert;
use function file_put_contents;
use function glob;
use function ini_get;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath_cache_get;
use function rmdir;
use function symlink;
use function touch;
use function unlink;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


return new Test(
   description: 'Files follows the disk past PHP\'s realpath cache: a switched release, a pruned one, a deep folder, a repointed sidecar or PHP-source link, a name no longer out of the jail — and keeps that cache on a refusal',
   test: function () {
      // ! A deploy folder — releases and the `current` symlink that is the
      //   jail — and an outside folder, made and removed by this spec
      $deploy = __DIR__ . '/deploy';
      $outside = __DIR__ . '/deploy-outside';
      // ! Disable Files' in-memory cache here so @8 directly exercises
      //   uncached admit()/realpath_cache preservation on warm & refused files
      $Files = new class ('deploy', precompressed: true, maxMemory: 0) extends Files {
         public string $base {
            get => __DIR__ . '/deploy/current/';
         }
      };
      // @ Change the disk from another process — PHP drops its own realpath
      //   cache when this process unlinks or links, not when another does
      $change = static function (string $code) use ($deploy, $outside): void {
         $Process = proc_open([PHP_BINARY, '-r', $code, '--', $deploy, $outside], [], $pipes);
         if ($Process !== false) {
            proc_close($Process);
         }
      };
      $serve = static function (string $name, string $accept = '') use ($Files): false|Response {
         $Response = new Response;
         if ($accept !== '') {
            $Request = new Request;
            $Request->Header->adopt(['accept-encoding' => $accept]);
            new ReflectionProperty(Response::class, 'Request')->setValue($Response, $Request);
         }

         return $Files->serve($name, $Response, 'no-cache');
      };
      // ! Whether PHP holds a resolution of the name — each change below is
      //   made while it does, so a step passes only through the code that
      //   outlives that cache
      $cached = static function (string $name) use ($deploy): bool {
         return isset(realpath_cache_get()["{$deploy}/current/{$name}"]);
      };
      // ! Only the two folders of this spec; a symlink is removed, never followed
      $remove = static function (string $entry) use (&$remove): void {
         if (is_link($entry) === true || is_file($entry) === true) {
            unlink($entry);

            return;
         }
         if (is_dir($entry) === true) {
            foreach ((array) glob("{$entry}/*") as $child) {
               $remove((string) $child);
            }
            rmdir($entry);
         }
      };
      $clean = static function () use ($remove, $deploy, $outside): void {
         $remove($deploy);
         $remove($outside);
      };

      $clean();
      try {
         mkdir("{$deploy}/rel1", recursive: true);
         mkdir("{$deploy}/rel2/deep/a/b", recursive: true);
         mkdir("{$outside}/b", recursive: true);
         file_put_contents("{$deploy}/rel1/r.css", '/* r1 */');
         file_put_contents("{$deploy}/rel2/r.css", '/* r2 */');
         file_put_contents("{$deploy}/rel2/only2.css", '/* only2 */');
         file_put_contents("{$deploy}/rel2/deep/a/b/x.css", '/* deep */');
         file_put_contents("{$outside}/b/x.css", '/* outside deep */');
         file_put_contents("{$outside}/secret.css", '/* outside */');
         file_put_contents("{$deploy}/rel2/app.css", '/* app */');
         file_put_contents("{$deploy}/rel2/app.css.br1", 'br-one');
         file_put_contents("{$deploy}/rel2/app.css.br2", 'br-two');
         file_put_contents("{$deploy}/rel2/gen.php", '<?php $secret = 1;');
         file_put_contents("{$deploy}/rel2/b.txt", 'plain b');
         foreach (['app.css', 'app.css.br1', 'app.css.br2'] as $fixture) {
            touch("{$deploy}/rel2/{$fixture}", 1700000000);
         }
         symlink('app.css.br1', "{$deploy}/rel2/app.css.br");
         symlink("{$outside}/secret.css", "{$deploy}/rel2/x.css");
         symlink("{$outside}/secret.css", "{$deploy}/rel2/out.css");
         symlink('gen.php', "{$deploy}/rel2/a.txt");
         symlink('r.css', "{$deploy}/rel2/alias.css");
         symlink("{$deploy}/rel1", "{$deploy}/current");

         // ? PHP's realpath cache is on: every step below depends on it
         yield assert(
            assertion: (int) ini_get('realpath_cache_size') > 0 && (int) ini_get('realpath_cache_ttl') > 0,
            description: 'PHP\'s realpath cache is on (`realpath_cache_size`, `realpath_cache_ttl`)'
         );

         // @ 1: served through `current -> rel1`, then, elsewhere, `current`
         //   is switched to rel2 — a deploy — and a name only rel2 has is asked first
         $R1 = $serve('r.css');
         $Kept = $cached('r.css');
         $change('symlink("{$argv[1]}/rel2", "{$argv[1]}/next"); rename("{$argv[1]}/next", "{$argv[1]}/current");');
         $Only = $serve('only2.css');
         yield assert(
            assertion: $R1 !== false && $R1->Body->raw === '/* r1 */' && $Kept === true
               && $Only !== false && $Only->Body->raw === '/* only2 */',
            description: 'A name only the switched-to release has is served at once'
         );

         // @ 2: served from rel2, then, elsewhere, `current` is switched back
         $R2 = $serve('r.css');
         $Kept = $cached('r.css');
         $change('symlink("{$argv[1]}/rel1", "{$argv[1]}/next"); rename("{$argv[1]}/next", "{$argv[1]}/current");');
         $Back = $serve('r.css');
         yield assert(
            assertion: $R2 !== false && $R2->Body->raw === '/* r2 */' && $Kept === true
               && $Back !== false && $Back->Body->raw === '/* r1 */',
            description: 'A name both releases have is served from the release `current` leads to now'
         );

         // @ 3: elsewhere, `current` is switched to rel2 and rel1 is pruned
         $Kept = $cached('r.css');
         $change('symlink("{$argv[1]}/rel2", "{$argv[1]}/next"); rename("{$argv[1]}/next", "{$argv[1]}/current"); unlink("{$argv[1]}/rel1/r.css"); rmdir("{$argv[1]}/rel1");');
         $Pruned = $serve('r.css');
         yield assert(
            assertion: $Kept === true && $Pruned !== false && $Pruned->Body->raw === '/* r2 */',
            description: 'A name whose cached release was pruned is served from the release `current` leads to now'
         );

         // @ 4: served, then, elsewhere, a folder two levels above the file
         //   becomes a symlink out of the jail
         $Deep = $serve('deep/a/b/x.css');
         $Kept = $cached('deep/a/b/x.css');
         $change('rename("{$argv[1]}/rel2/deep/a", "{$argv[1]}/rel2/deep/a-old"); symlink($argv[2], "{$argv[1]}/rel2/deep/a");');
         yield assert(
            assertion: $Deep !== false && $Deep->Body->raw === '/* deep */' && $Kept === true
               && $serve('deep/a/b/x.css') === false,
            description: 'A name under a folder swapped, two levels up, for a symlink out of the jail is refused'
         );

         // @ 5: the sidecar is a symlink of the jail; elsewhere, it is repointed
         $One = $serve('app.css', 'br');
         $Kept = $cached('app.css.br');
         $change('symlink("app.css.br2", "{$argv[1]}/rel2/next.br"); rename("{$argv[1]}/rel2/next.br", "{$argv[1]}/rel2/app.css.br");');
         $Two = $serve('app.css', 'br');
         yield assert(
            assertion: $One !== false && $One->Body->raw === 'br-one' && $One->Header->get('Content-Encoding') === 'br'
               && $Kept === true
               && $Two !== false && $Two->Body->raw === 'br-two' && $Two->Header->get('Content-Encoding') === 'br',
            description: 'A sidecar symlink pointed at another sidecar of the jail is sent at its new target at once'
         );

         // @ 6: a symlink out of the jail is refused; elsewhere, it is
         //   replaced by a regular file
         $Out = $serve('x.css');
         $Kept = $cached('x.css');
         $change('unlink("{$argv[1]}/rel2/x.css"); file_put_contents("{$argv[1]}/rel2/x.css", "/* now */");');
         $Now = $serve('x.css');
         yield assert(
            assertion: $Out === false && $Kept === true && $Now !== false && $Now->Body->raw === '/* now */',
            description: 'A name once a symlink out of the jail, now a regular file of it, is served at once'
         );

         // @ 7: a symlink to a PHP source is refused; elsewhere, it is
         //   repointed to a public file
         $Source = $serve('a.txt');
         $Kept = $cached('a.txt');
         $change('symlink("b.txt", "{$argv[1]}/rel2/next.txt"); rename("{$argv[1]}/rel2/next.txt", "{$argv[1]}/rel2/a.txt");');
         $Public = $serve('a.txt');
         yield assert(
            assertion: $Source === false && $Kept === true && $Public !== false && $Public->Body->raw === 'plain b',
            description: 'A name once a symlink to a PHP source, now one to a public file, is served at once'
         );

         // @ 8: cached names, then refusals and a name through a symlink of
         //   the jail, twice each — none of them drops PHP's cache (the
         //   symlink resolves `r.css` again, so another name tells for it)
         $R = $serve('r.css');
         $Other = $serve('only2.css');
         $Refused = [
            $serve('nope.css'), $serve('nope.css'),
            $serve('out.css'), $serve('out.css'),
            $serve('gen.php'), $serve('gen.php'),
         ];
         $KeptRefused = $cached('r.css');
         $Alias = $serve('alias.css');
         $Again = $serve('alias.css');
         yield assert(
            assertion: $R !== false && $Other !== false && $Refused === [false, false, false, false, false, false]
               && $KeptRefused === true
               && $Alias !== false && $Alias->Body->raw === '/* r2 */'
               && $Again !== false && $Again->Body->raw === '/* r2 */'
               && $cached('only2.css') === true,
            description: 'A missing name, a symlink out of the jail, a PHP source and a symlink of the jail keep PHP\'s realpath cache'
         );
      }
      finally {
         $clean();
      }
   }
);
