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


use const PHP_BINARY;
use function assert;
use function file_put_contents;
use function glob;
use function hrtime;
use function is_dir;
use function is_file;
use function is_link;
use function link;
use function mkdir;
use function proc_close;
use function proc_open;
use function rename;
use function rmdir;
use function symlink;
use function touch;
use function unlink;
use ReflectionClass;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


return new Test(
   description: 'Files verifies ancestor folders once per event loop wakeup, for at most 1 ms, and the file and its sidecars on every hit',
   test: function () {
      // ! A loop that never runs: the spec moves its wakeup stamp by hand
      $PreviousEvent = isSet(TCP_Server_CLI::$Event) === true ? TCP_Server_CLI::$Event : null;
      $Loop = new ReflectionClass(Select::class)->newInstanceWithoutConstructor();
      $Wake = new ReflectionProperty(Select::class, 'wakeNS');
      $Started = new ReflectionProperty(Files::class, 'ancestryNS');
      $Ancestry = new ReflectionProperty(Files::class, 'ancestry');

      $jail = __DIR__ . '/cache-jail';
      $outside = __DIR__ . '/cache-outside';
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
      $serve = static function (Files $Files, string $name): false|string {
         $Request = new Request;
         $Request->Header->adopt(['accept-encoding' => 'br']);
         $Response = new Response;
         new ReflectionProperty(Response::class, 'Request')->setValue($Response, $Request);
         $Served = $Files->serve($name, $Response, 'public, max-age=3600');
         return $Served === false ? false : $Served->Body->raw;
      };
      // ! Holds the 1 ms bound open: it starts in the future, so a slow machine cannot close it
      $hold = static function (Files $Files) use ($Started): void {
         $Started->setValue($Files, (int) hrtime(true) + 1_000_000_000);
      };
      // ! Moves `sub` out of the jail and links it back: same file, now reached through a link that escapes
      $escape = static function () use ($jail, $outside): void {
         rename("{$jail}/sub", "{$outside}/sub");
         symlink("{$outside}/sub", "{$jail}/sub");
      };
      $return = static function () use ($jail, $outside): void {
         unlink("{$jail}/sub");
         rename("{$outside}/sub", "{$jail}/sub");
      };
      $boot = static fn (float $revalidate = 0.0, bool $precompressed = true): Files
         => new class ('cache-jail', precompressed: $precompressed, revalidate: $revalidate) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };

      $remove($jail);
      $remove($outside);
      try {
         TCP_Server_CLI::$Event = $Loop;

         $t0 = 1700000100;
         mkdir("{$jail}/sub", recursive: true);
         mkdir($outside);
         foreach (['one.css' => 'one-v1', 'two.css' => 'two-v1', 'two.css.br' => 'two-br-v1'] as $name => $body) {
            file_put_contents("{$jail}/sub/{$name}", $body);
            touch("{$jail}/sub/{$name}", $t0);
         }

         // @ 1: Same pass, within the bound: the folders verified by one hit serve the next one, of any file
         $Files = $boot();
         $Wake->setValue($Loop, 1);
         $serve($Files, 'sub/one.css');
         $serve($Files, 'sub/two.css');
         $serve($Files, 'sub/one.css');
         $verified = $Ancestry->getValue($Files);
         $escape();
         $hold($Files);
         $same = $serve($Files, 'sub/two.css');

         yield assert(
            assertion: isSet($verified["{$jail}/sub"], $verified[$jail]) === true && $same === 'two-br-v1',
            description: 'A hit in the same pass reuses the folders another file verified'
         );

         // @ 2: The next pass sees the escape, however little time went by
         $Wake->setValue($Loop, 2);
         $hold($Files);
         $next = $serve($Files, 'sub/two.css');
         $dropped = $Ancestry->getValue($Files);

         yield assert(
            assertion: $next === false && $dropped === [],
            description: 'The next pass verifies the folders again and refuses the escaped file'
         );

         // @ 3: The same pass sees it once the bound is over (a long pass, or a handler resumed by a timer)
         $return();
         $Files = $boot();
         $serve($Files, 'sub/one.css');
         $serve($Files, 'sub/one.css');
         $escape();
         $Started->setValue($Files, (int) hrtime(true) - 1_000_000);
         $late = $serve($Files, 'sub/one.css');

         yield assert(
            assertion: $late === false,
            description: 'A pass longer than 1 ms verifies the folders again'
         );

         // @ 4: One file refused drops what the pass had verified, so the others follow it
         $return();
         mkdir("{$jail}/deep/sub", recursive: true);
         file_put_contents("{$jail}/deep/sub/three.css", 'three-v1');
         $Files = $boot();
         $Wake->setValue($Loop, 3);
         $serve($Files, 'sub/one.css');
         $serve($Files, 'sub/one.css');
         $serve($Files, 'deep/sub/three.css');
         $escape();
         rename("{$jail}/deep", "{$outside}/deep");
         symlink("{$outside}/deep", "{$jail}/deep");
         $hold($Files);
         $three = $serve($Files, 'deep/sub/three.css');
         $hold($Files);
         $one = $serve($Files, 'sub/one.css');

         yield assert(
            assertion: $three === false && $one === false,
            description: 'A folder found changed drops every folder the pass had verified'
         );

         // @ 5: Without a wakeup stamp (no loop, or a loop that has not dispatched yet) every hit is strict
         $return();
         $Files = $boot();
         $Wake->setValue($Loop, 0);
         $serve($Files, 'sub/one.css');
         $serve($Files, 'sub/one.css');
         $escape();
         $hold($Files);
         $strict = $serve($Files, 'sub/one.css');

         yield assert(
            assertion: $strict === false,
            description: 'Outside an event loop pass the folders are verified on every hit'
         );

         // @ 6: flush() drops the verified folders with the cache
         $return();
         $Files = $boot();
         $Wake->setValue($Loop, 4);
         $serve($Files, 'sub/one.css');
         $serve($Files, 'sub/one.css');
         $held = $Ancestry->getValue($Files);
         $Files->flush();

         yield assert(
            assertion: $held !== [] && $Ancestry->getValue($Files) === [],
            description: 'flush() drops the folders the pass had verified'
         );

         // @ 7: In the same pass, bytes follow the disk: file, sidecar and a repointed release, hard links included
         foreach (['r1' => 'v1', 'r2' => 'v2'] as $release => $version) {
            mkdir("{$jail}/{$release}");
            file_put_contents("{$jail}/{$release}/app.js", "app-{$version}");
            touch("{$jail}/{$release}/app.js", $t0);
         }
         file_put_contents("{$jail}/r1/lib.js", 'lib-raw');
         touch("{$jail}/r1/lib.js", $t0);
         link("{$jail}/r1/lib.js", "{$jail}/r2/lib.js");
         file_put_contents("{$jail}/r1/lib.js.br", 'lib-br-v1');
         file_put_contents("{$jail}/r2/lib.js.br", 'lib-br-v2');
         symlink('r1', "{$jail}/current");

         $Files = $boot();
         $Wake->setValue($Loop, 5);
         $before = [];
         foreach (['current/app.js', 'current/lib.js', 'sub/one.css', 'sub/two.css'] as $name) {
            $serve($Files, $name);
            $before[] = $serve($Files, $name);
         }
         // Same length and mtime: only `ino`/`ctime` tell them apart
         foreach (['one.css' => 'one-v2', 'two.css.br' => 'two-br-v2'] as $name => $body) {
            file_put_contents("{$jail}/sub/{$name}.next", $body);
            touch("{$jail}/sub/{$name}.next", $t0);
            rename("{$jail}/sub/{$name}.next", "{$jail}/sub/{$name}");
         }
         symlink('r2', "{$jail}/current.next");
         rename("{$jail}/current.next", "{$jail}/current");
         $after = [];
         foreach (['current/app.js', 'current/lib.js', 'sub/one.css', 'sub/two.css'] as $name) {
            $hold($Files);
            $after[] = $serve($Files, $name);
         }

         yield assert(
            assertion: $before === ['app-v1', 'lib-br-v1', 'one-v1', 'two-br-v1']
               && $after === ['app-v2', 'lib-br-v2', 'one-v2', 'two-br-v2'],
            description: 'A file, a sidecar or a release replaced within the pass is served at once'
         );

         // @ 8: Links, sidecars that come and go, and a deleted file follow the disk in the same pass too
         file_put_contents("{$jail}/sub/x1.css", 'x1');
         file_put_contents("{$jail}/sub/x2.css", 'x2');
         file_put_contents("{$jail}/sub/target.css", 'target-v1');
         file_put_contents("{$jail}/sub/gone.css", 'gone');
         file_put_contents("{$jail}/sub/added.css", 'added-raw');
         file_put_contents("{$jail}/sub/removed.css", 'removed-raw');
         file_put_contents("{$jail}/sub/removed.css.br", 'removed-br');
         symlink('x1.css', "{$jail}/sub/link.css");
         symlink('target.css', "{$jail}/sub/pinned.css");
         $names = ['link', 'pinned', 'gone', 'added', 'removed'];
         $Files = $boot();
         $Wake->setValue($Loop, 6);
         $before = [];
         foreach ($names as $name) {
            $serve($Files, "sub/{$name}.css");
            $before[] = $serve($Files, "sub/{$name}.css");
         }
         symlink('x2.css', "{$jail}/sub/link.next");
         rename("{$jail}/sub/link.next", "{$jail}/sub/link.css");
         file_put_contents("{$jail}/sub/target.next", 'target-v2');
         rename("{$jail}/sub/target.next", "{$jail}/sub/target.css");
         unlink("{$jail}/sub/gone.css");
         file_put_contents("{$jail}/sub/added.css.br", 'added-br');
         unlink("{$jail}/sub/removed.css.br");
         $after = [];
         foreach ($names as $name) {
            $hold($Files);
            $after[] = $serve($Files, "sub/{$name}.css");
         }

         yield assert(
            assertion: $before === ['x1', 'target-v1', 'gone', 'added-raw', 'removed-br']
               && $after === ['x2', 'target-v2', false, 'added-br', 'removed-raw'],
            description: 'A link, its target, a new or removed sidecar and a deleted file are noticed within the pass'
         );

         // @ 9: Another process replaces the file: PHP's own stat cache must not answer for it
         $Files = $boot(precompressed: false);
         $Wake->setValue($Loop, 7);
         $serve($Files, 'sub/one.css');
         $first = $serve($Files, 'sub/one.css');
         $hold($Files);
         $serve($Files, 'sub/one.css');
         // ? A write, a rename or an unlink made here would clear the stat cache by itself
         $Process = proc_open(
            [
               PHP_BINARY, '-r', 'file_put_contents("{$argv[1]}.next", "one-v3"); rename("{$argv[1]}.next", $argv[1]);',
               '--', "{$jail}/sub/one.css"
            ],
            [],
            $pipes
         );
         if ($Process !== false) {
            proc_close($Process);
         }
         $hold($Files);
         $second = $serve($Files, 'sub/one.css');

         yield assert(
            assertion: $first === 'one-v2' && $second === 'one-v3',
            description: 'A file replaced by another process is noticed within the pass'
         );

         // @ 10: The bound starts when the pass verifies its first folder, and no later hit moves it
         $Files = $boot();
         $Wake->setValue($Loop, 8);
         $serve($Files, 'sub/one.css');
         $Wake->setValue($Loop, 9);
         $opened = (int) hrtime(true);
         $serve($Files, 'sub/one.css');
         $closed = (int) hrtime(true);
         $start = $Started->getValue($Files);
         $serve($Files, 'r1/app.js');
         $hold($Files);
         $held = $Started->getValue($Files);
         $serve($Files, 'sub/one.css');
         $serve($Files, 'r1/app.js');
         $serve($Files, 'r1/app.js');

         yield assert(
            assertion: $start >= $opened && $start <= $closed
               && $Started->getValue($Files) === $held
               && isSet($Ancestry->getValue($Files)["{$jail}/r1"]) === true,
            description: 'The 1 ms bound starts with the pass and does not slide with its hits'
         );

         // @ 11: A folder verified for one file says nothing for a file that was cached through what it was before
         mkdir("{$jail}/r1/x");
         mkdir("{$outside}/x");
         file_put_contents("{$jail}/r1/x/lib.js", 'escaped');
         link("{$jail}/r1/x/lib.js", "{$outside}/x/lib.js");
         symlink("{$outside}/x", "{$jail}/r2/x");
         symlink('r1', "{$jail}/current.next");
         rename("{$jail}/current.next", "{$jail}/current");
         $Files = $boot();
         $Wake->setValue($Loop, 10);
         foreach (['current/x/lib.js', 'current/app.js', 'current/x/lib.js', 'current/app.js'] as $name) {
            $serve($Files, $name);
         }
         symlink('r2', "{$jail}/current.next");
         rename("{$jail}/current.next", "{$jail}/current");
         $Wake->setValue($Loop, 11);
         $serve($Files, 'current/app.js');
         $Wake->setValue($Loop, 12);
         $app = $serve($Files, 'current/app.js');
         $hold($Files);
         $lib = $serve($Files, 'current/x/lib.js');

         yield assert(
            assertion: $app === 'app-v2' && $lib === false,
            description: 'A folder is reused only by files that expect it exactly as it was verified'
         );

         // @ 12: Throttled checks (revalidate > 0) share nothing: a due check reads the folders itself
         $Files = $boot(revalidate: 1e-9);
         $Wake->setValue($Loop, 13);
         $serve($Files, 'sub/two.css');
         $serve($Files, 'sub/one.css');
         $serve($Files, 'sub/two.css');
         $escape();
         $hold($Files);
         $throttled = $serve($Files, 'sub/two.css');
         $return();

         yield assert(
            assertion: $throttled === false,
            description: 'With revalidate > 0 a due check never reuses the folders of another one'
         );

         // @ 13: The native `Io\Poll` loop shares its wakeups the same way
         $PollLoop = new ReflectionClass(Poll::class)->newInstanceWithoutConstructor();
         $PollWake = new ReflectionProperty(Poll::class, 'wakeNS');
         TCP_Server_CLI::$Event = $PollLoop;
         $Files = $boot();
         $PollWake->setValue($PollLoop, 1);
         $serve($Files, 'sub/one.css');
         $serve($Files, 'sub/one.css');
         $escape();
         $hold($Files);
         $shared = $serve($Files, 'sub/one.css');
         $PollWake->setValue($PollLoop, 2);
         $hold($Files);
         $renewed = $serve($Files, 'sub/one.css');
         $return();

         yield assert(
            assertion: $shared === 'one-v3' && $renewed === false,
            description: 'The Poll loop reuses the folders within a wakeup and drops them at the next one'
         );
      }
      finally {
         // ? A typed static property cannot go back to uninitialized: leave a loop with no wakeup
         $Wake->setValue($Loop, 0);
         TCP_Server_CLI::$Event = $PreviousEvent ?? $Loop;
         $remove($jail);
         $remove($outside);
      }
   }
);
