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


use const INF;
use const NAN;
use const PHP_BINARY;
use const PHP_INT_MAX;
use function assert;
use function clearstatcache;
use function file_put_contents;
use function glob;
use function is_dir;
use function is_file;
use function is_link;
use function link;
use function lstat;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rename;
use function rmdir;
use function stat;
use function str_repeat;
use function strlen;
use function symlink;
use function touch;
use function unlink;
use function usleep;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


return new Test(
   description: 'Files bounded LRU cache: config hooks, strict lstat freshness (same-size mv, sidecars, symlinks, releases), LRU eviction, maxFileSize, revalidate TTL, flush and opt-out',
   test: function () {
      // @ 1: Defaults, clamping and virtual hooks on Statics/SPA
      $DefaultFiles = new Files('statics');
      $DefaultStatics = new Statics;
      $DefaultSPA = new SPA;
      $CustomStatics = new Statics(path: 'assets', precompressed: true, maxMemory: 4096, maxFileSize: 1024, revalidate: 0.25);
      $CustomSPA = new SPA(path: 'spa', precompressed: true, maxMemory: 8192, maxFileSize: 2048, revalidate: 0.5);
      $DisabledFiles = new Files('statics', maxMemory: 0, maxFileSize: 1024, revalidate: -2.0);
      $ClampedFiles = new Files('statics', maxMemory: 512, maxFileSize: 4096);
      $NanFiles = new Files('statics', revalidate: NAN);
      $InfFiles = new Files('statics', revalidate: INF);
      $HugeFiles = new Files('statics', revalidate: 1e15);
      $TinyFiles = new Files('statics', revalidate: 1e-12);
      $RevalidateNsProp = new ReflectionProperty(Files::class, 'revalidateNs');

      yield assert(
         assertion: $DefaultFiles->maxMemory === 16_777_216
            && $DefaultFiles->maxFileSize === 524_288
            && $DefaultFiles->revalidate === 0.0
            && $DefaultStatics->maxMemory === 16_777_216
            && $DefaultSPA->maxMemory === 16_777_216
            && $CustomStatics->maxMemory === 4096 && $CustomStatics->maxFileSize === 1024 && $CustomStatics->revalidate === 0.25
            && $CustomSPA->maxMemory === 8192 && $CustomSPA->maxFileSize === 2048 && $CustomSPA->revalidate === 0.5
            && $DisabledFiles->maxMemory === 0 && $DisabledFiles->maxFileSize === 0 && $DisabledFiles->revalidate === 0.0
            && $ClampedFiles->maxMemory === 512 && $ClampedFiles->maxFileSize === 512
            && $NanFiles->revalidate === 0.0 && $RevalidateNsProp->getValue($NanFiles) === 0
            && $RevalidateNsProp->getValue($InfFiles) === PHP_INT_MAX
            && $RevalidateNsProp->getValue($HugeFiles) === PHP_INT_MAX
            && $RevalidateNsProp->getValue($TinyFiles) === 1
            && new ReflectionProperty(Statics::class, 'maxMemory')->isVirtual() === true
            && new ReflectionProperty(Statics::class, 'maxFileSize')->isVirtual() === true
            && new ReflectionProperty(Statics::class, 'revalidate')->isVirtual() === true
            && new ReflectionProperty(SPA::class, 'maxMemory')->isVirtual() === true
            && new ReflectionProperty(SPA::class, 'maxFileSize')->isVirtual() === true
            && new ReflectionProperty(SPA::class, 'revalidate')->isVirtual() === true,
         description: 'Defaults, clamping, NaN/INF saturation, zero-disabling and virtual property hooks on Statics and SPA match Files'
      );

      // ! Isolated temporary jail and outside folder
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
      $change = static function (string $code) use ($jail, $outside): void {
         $Process = proc_open([PHP_BINARY, '-r', $code, '--', $jail, $outside], [], $pipes);
         if ($Process !== false) {
            proc_close($Process);
         }
      };
      $serve = static function (Files $Files, string $name, string $accept = ''): false|Response {
         $Response = new Response;
         if ($accept !== '') {
            $Request = new Request;
            $Request->Header->adopt(['accept-encoding' => $accept]);
            new ReflectionProperty(Response::class, 'Request')->setValue($Response, $Request);
         }
         return $Files->serve($name, $Response, 'public, max-age=3600');
      };

      $remove($jail);
      $remove($outside);
      try {
         mkdir("{$jail}/sub", recursive: true);
         mkdir($outside, recursive: true);

         $t0 = 1700000100;
         file_put_contents("{$jail}/app.js", 'console.log("v1");');
         file_put_contents("{$jail}/app.js.br", 'BR-DATA-V1');
         touch("{$jail}/app.js", $t0);
         touch("{$jail}/app.js.br", $t0);
         file_put_contents("{$jail}/raw.txt", 'plain-v1');
         touch("{$jail}/raw.txt", $t0);
         file_put_contents("{$jail}/big.txt", str_repeat('X', 256));
         file_put_contents("{$jail}/moved.css", '/* moved */');
         file_put_contents("{$outside}/secret.css", '/* outside */');

         // @ 2: Strict revalidate=0.0 follows same-length mv replacements (original & sidecar), sidecar addition/removal, and moved-out symlink swap
         $Strict = new class ('cache-jail', precompressed: true, maxMemory: 65_536, maxFileSize: 128, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };

         $R1 = $serve($Strict, 'app.js', 'br;q=1, gzip;q=0.8');
         $R2 = $serve($Strict, 'app.js', 'br;q=1, gzip;q=0.8');

         // Same exact length atomic mv replacement of BOTH file and .br (HttpArena static_staleness_probe pattern)
         file_put_contents("{$jail}/app.js.tmp", 'console.log("v2");');
         touch("{$jail}/app.js.tmp", $t0);
         rename("{$jail}/app.js.tmp", "{$jail}/app.js");
         file_put_contents("{$jail}/app.js.br.tmp", 'BR-DATA-V2');
         touch("{$jail}/app.js.br.tmp", $t0);
         rename("{$jail}/app.js.br.tmp", "{$jail}/app.js.br");
         $R3 = $serve($Strict, 'app.js', 'br;q=1, gzip;q=0.8');
         $R4 = $serve($Strict, 'app.js', 'identity');

         // Newly created sidecar on previously raw-only file + removal
         $Raw1 = $serve($Strict, 'raw.txt', 'br');
         file_put_contents("{$jail}/raw.txt.br", 'RAW-BR-1');
         touch("{$jail}/raw.txt.br", $t0);
         $Raw2 = $serve($Strict, 'raw.txt', 'br');
         unlink("{$jail}/raw.txt.br");
         $Raw3 = $serve($Strict, 'raw.txt', 'br');

         // Move file out of jail and symlink back under same name (same target inode)
         $Moved1 = $serve($Strict, 'moved.css');
         $change('rename("{$argv[1]}/moved.css", "{$argv[2]}/moved.css"); symlink("{$argv[2]}/moved.css", "{$argv[1]}/moved.css");');
         $Moved2 = $serve($Strict, 'moved.css');

         yield assert(
            assertion: $R1 !== false && $R1->Body->raw === 'BR-DATA-V1' && $R1->Header->get('Content-Encoding') === 'br'
               && $R2 !== false && $R2->Body->raw === 'BR-DATA-V1'
               && $R3 !== false && $R3->Body->raw === 'BR-DATA-V2' && $R3->Header->get('Vary') === 'Accept-Encoding'
               && $R4 !== false && $R4->Body->raw === 'console.log("v2");' && $R4->Header->get('Content-Encoding') === ''
               && $Raw1 !== false && $Raw1->Body->raw === 'plain-v1' && $Raw1->Header->get('Vary') === ''
               && $Raw2 !== false && $Raw2->Body->raw === 'RAW-BR-1' && $Raw2->Header->get('Content-Encoding') === 'br'
               && $Raw3 !== false && $Raw3->Body->raw === 'plain-v1' && $Raw3->Header->get('Vary') === ''
               && $Moved1 !== false && $Moved1->Body->raw === '/* moved */'
               && $Moved2 === false,
            description: 'Strict cache (revalidate: 0.0) flips immediately on same-size mv replacement, sidecar add/remove, and same-inode symlink escape'
         );

         // @ 3: Bounded LRU eviction + maxFileSize exclusion (tested with revalidate=60.0 to distinguish cache hit vs disk reload)
         file_put_contents("{$jail}/a.css", str_repeat('a', 40));
         file_put_contents("{$jail}/b.css", str_repeat('b', 40));
         file_put_contents("{$jail}/c.css", str_repeat('c', 40));

         $LRU = new class ('cache-jail', precompressed: false, maxMemory: 100, maxFileSize: 100, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };

         // Fill a (40) + b (40) = 80 <= 100; promote a to MRU; insert c (40) -> evicts b (LRU)
         $serve($LRU, 'a.css');
         $serve($LRU, 'b.css');
         $serve($LRU, 'a.css');
         $serve($LRU, 'c.css');

         // Oversized file (> maxFileSize=100) never enters cache
         $Big1 = $serve($LRU, 'big.txt');

         // Mutate all four on disk: a & c stay cached within revalidate=60s; b (evicted) & big (uncached) reload from disk
         file_put_contents("{$jail}/a.css", str_repeat('A', 40));
         file_put_contents("{$jail}/b.css", str_repeat('B', 40));
         file_put_contents("{$jail}/c.css", str_repeat('C', 40));
         file_put_contents("{$jail}/big.txt", str_repeat('Y', 256));

         // Check a & c first (both stayed cached -> keep lowercase within revalidate=60s), then b (was evicted -> reloads 'B') and big (never cached -> reloads 'Y')
         $A2 = $serve($LRU, 'a.css');
         $C2 = $serve($LRU, 'c.css');
         $B2 = $serve($LRU, 'b.css');
         $Big2 = $serve($LRU, 'big.txt');

         // flush() forces immediate reload of cached entries too
         $LRU->flush();
         $A3 = $serve($LRU, 'a.css');

         yield assert(
            assertion: $Big1 !== false && $Big1->Body->raw === str_repeat('X', 256)
               && $Big2 !== false && $Big2->Body->raw === str_repeat('Y', 256)
               && $A2 !== false && $A2->Body->raw === str_repeat('a', 40)
               && $B2 !== false && $B2->Body->raw === str_repeat('B', 40)
               && $C2 !== false && $C2->Body->raw === str_repeat('c', 40)
               && $A3 !== false && $A3->Body->raw === str_repeat('A', 40),
            description: 'LRU evicts least-recently-used entry past maxMemory, skips files above maxFileSize, and flush() drops cached entries'
         );

         // @ 4: Revalidate window holds cached bytes within TTL (60s immune to CI stalls) and observes disk after real sub-second expiry; maxMemory=0 disables cache completely
         file_put_contents("{$jail}/ttl.txt", 'ttl-v1');
         $TTLHold = new class ('cache-jail', precompressed: false, maxMemory: 4096, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         $T1 = $serve($TTLHold, 'ttl.txt');
         file_put_contents("{$jail}/ttl.txt.next", 'ttl-v2');
         rename("{$jail}/ttl.txt.next", "{$jail}/ttl.txt");
         $T2 = $serve($TTLHold, 'ttl.txt');

         $TTLExpire = new class ('cache-jail', precompressed: false, maxMemory: 4096, maxFileSize: 1024, revalidate: 0.05) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         $T2b = $serve($TTLExpire, 'ttl.txt');
         file_put_contents("{$jail}/ttl.txt.next", 'ttl-v2b');
         rename("{$jail}/ttl.txt.next", "{$jail}/ttl.txt");
         usleep(80_000);
         $T3 = $serve($TTLExpire, 'ttl.txt');

         $Uncached = new class ('cache-jail', precompressed: false, maxMemory: 0, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         $U1 = $serve($Uncached, 'ttl.txt');
         file_put_contents("{$jail}/ttl.txt.next", 'ttl-v3');
         rename("{$jail}/ttl.txt.next", "{$jail}/ttl.txt");
         $U2 = $serve($Uncached, 'ttl.txt');

         yield assert(
            assertion: $T1 !== false && $T1->Body->raw === 'ttl-v1'
               && $T2 !== false && $T2->Body->raw === 'ttl-v1'
               && $T2b !== false && $T2b->Body->raw === 'ttl-v2'
               && $T3 !== false && $T3->Body->raw === 'ttl-v2b'
               && $U1 !== false && $U1->Body->raw === 'ttl-v2b'
               && $U2 !== false && $U2->Body->raw === 'ttl-v3',
            description: 'revalidate > 0 throttles lstat() until expiry and then reloads; maxMemory: 0 disables caching completely'
         );

         // @ 5: Ancestor folder & symlink-chain escapes (same-inode move + symlink back, hardlinked single-alias repoint, dir chain, file->php chain)
         mkdir("{$jail}/sub2", recursive: true);
         mkdir("{$jail}/sub3", recursive: true);
         mkdir("{$jail}/real_chain", recursive: true);
         file_put_contents("{$jail}/sub/nested.css", '/* nested */');
         file_put_contents("{$jail}/sub2/real.css", '/* real */');
         file_put_contents("{$jail}/sub3/item.css", '/* item */');
         link("{$jail}/sub3/item.css", "{$outside}/item.css");
         file_put_contents("{$jail}/real_chain/chain.css", '/* chain */');
         link("{$jail}/real_chain/chain.css", "{$outside}/chain.css");
         file_put_contents("{$jail}/real_chain/data.txt", 'plain-data');
         link("{$jail}/real_chain/data.txt", "{$jail}/real_chain/config.php");
         symlink('sub2/real.css', "{$jail}/link-sub.css");
         symlink('sub3', "{$jail}/alias-dir");
         symlink('real_chain', "{$jail}/d2");
         symlink('d2', "{$jail}/d1");
         symlink('real_chain/data.txt', "{$jail}/hop.txt");
         symlink('hop.txt', "{$jail}/pub.txt");

         $Anc1 = $serve($Strict, 'sub/nested.css');
         $change('rename("{$argv[1]}/sub", "{$argv[2]}/sub"); symlink("{$argv[2]}/sub", "{$argv[1]}/sub");');
         $Anc2 = $serve($Strict, 'sub/nested.css');

         $LinkSub1 = $serve($Strict, 'link-sub.css');
         $change('rename("{$argv[1]}/sub2", "{$argv[2]}/sub2"); symlink("{$argv[2]}/sub2", "{$argv[1]}/sub2");');
         $LinkSub2 = $serve($Strict, 'link-sub.css');

         // Hardlinked outside/item.css keeps exact same target inode so repointed alias-dir strictly tests symlink-ancestor + live readlink() walk
         $AliasDir1 = $serve($Strict, 'alias-dir/item.css');
         $change('symlink("{$argv[2]}", "{$argv[1]}/alias-dir.next"); rename("{$argv[1]}/alias-dir.next", "{$argv[1]}/alias-dir");');
         $AliasDir2 = $serve($Strict, 'alias-dir/item.css');
         $AliasDir3 = $serve($Strict, 'alias-dir/item.css');

         // Multi-hop directory symlink chain (d1 -> d2 -> real_chain; repoint intermediate d2 -> outside)
         $ChainDir1 = $serve($Strict, 'd1/chain.css');
         $change('symlink("{$argv[2]}", "{$argv[1]}/d2.next"); rename("{$argv[1]}/d2.next", "{$argv[1]}/d2");');
         $ChainDir2 = $serve($Strict, 'd1/chain.css');

         // Multi-hop file symlink chain (pub.txt -> hop.txt -> real_chain/data.txt; repoint hop.txt -> config.php with same inode)
         $ChainPhp1 = $serve($Strict, 'pub.txt');
         $change('symlink("real_chain/config.php", "{$argv[1]}/hop.next"); rename("{$argv[1]}/hop.next", "{$argv[1]}/hop.txt");');
         $ChainPhp2 = $serve($Strict, 'pub.txt');

         // Cold admit() -> walk() against stale realpath_cache (R3-M1: exercises $cur !== $expectedPath without verify() clearing realpath_cache)
         symlink('real_chain/data.txt', "{$jail}/cold-hop.txt");
         symlink('cold-hop.txt', "{$jail}/cold-pub.txt");
         $ColdPhp1 = $serve($Strict, 'cold-pub.txt');
         $Strict->flush();
         $change('symlink("real_chain/config.php", "{$argv[1]}/cold-hop.next"); rename("{$argv[1]}/cold-hop.next", "{$argv[1]}/cold-hop.txt");');
         $ColdPhp2 = $serve($Strict, 'cold-pub.txt');

         // Multi-hop symlinked jail base (statics -> build/dist, build -> build_v1 -> switch build -> build_v2 whose sub escapes back to build_v1)
         mkdir("{$jail}/multi_base/build_v1/dist/sub", recursive: true);
         mkdir("{$jail}/multi_base/build_v2/dist", recursive: true);
         file_put_contents("{$jail}/multi_base/build_v1/dist/sub/app.css", '/* v1-secret */');
         file_put_contents("{$jail}/multi_base/build_v1/dist/sub/app.css.br", 'br-v1-secret');
         touch("{$jail}/multi_base/build_v1/dist/sub/app.css", $t0);
         touch("{$jail}/multi_base/build_v1/dist/sub/app.css.br", $t0);
         symlink('build_v1', "{$jail}/multi_base/build");
         symlink('build/dist', "{$jail}/multi_base/statics");
         symlink('../../build_v1/dist/sub', "{$jail}/multi_base/build_v2/dist/sub");

         $MultiBase = new class ('cache-jail/multi_base/statics', precompressed: true, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/multi_base/statics/';
            }
         };
         $MB1Raw = $serve($MultiBase, 'sub/app.css');
         $MB1Br = $serve($MultiBase, 'sub/app.css', 'br');
         $change('symlink("build_v2", "{$argv[1]}/multi_base/build.next"); rename("{$argv[1]}/multi_base/build.next", "{$argv[1]}/multi_base/build");');
         $MB2Raw = $serve($MultiBase, 'sub/app.css');
         $MB2Br = $serve($MultiBase, 'sub/app.css', 'br');

         // R4-M1: Cold multi-hop base swap (warm realpath_cache -> flush() -> switch build -> cold walk() $baseCur !== $root)
         $change('symlink("build_v1", "{$argv[1]}/multi_base/build.next"); rename("{$argv[1]}/multi_base/build.next", "{$argv[1]}/multi_base/build");');
         $MBCold1 = $serve($MultiBase, 'sub/app.css');
         $MultiBase->flush();
         $change('symlink("build_v2", "{$argv[1]}/multi_base/build.next"); rename("{$argv[1]}/multi_base/build.next", "{$argv[1]}/multi_base/build");');
         $MBCold2 = $serve($MultiBase, 'sub/app.css');

         // R4-H1 + R5-L4: Non-canonical $baseDir with '..' (dir_a/../statics) AND strict ancestor move above $root
         mkdir("{$jail}/noncan/dir_a", recursive: true);
         mkdir("{$jail}/noncan/statics/sub", recursive: true);
         mkdir("{$jail}/noncan/evil/box", recursive: true);
         mkdir("{$jail}/noncan/evil/statics", recursive: true);
         file_put_contents("{$jail}/noncan/statics/sub/app.css", '/* noncan */');
         symlink('../../statics/sub', "{$jail}/noncan/evil/statics/sub");
         $NonCan = new class ('cache-jail/noncan/dir_a/../statics', precompressed: false, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/noncan/dir_a/../statics/';
            }
         };
         $NC1 = $serve($NonCan, 'sub/app.css');
         $change('rmdir("{$argv[1]}/noncan/dir_a"); symlink("{$argv[1]}/noncan/evil/box", "{$argv[1]}/noncan/dir_a");');
         $NC2 = $serve($NonCan, 'sub/app.css');

         mkdir("{$jail}/anc_base/top/sub", recursive: true);
         mkdir("{$jail}/anc_base/top/real_dist/sub", recursive: true);
         mkdir("{$jail}/anc_base/v2/top/real_dist", recursive: true);
         file_put_contents("{$jail}/anc_base/top/real_dist/sub/app.css", '/* anc-base */');
         symlink('../../top/real_dist', "{$jail}/anc_base/top/sub/link_dist");
         symlink('../../old_top/real_dist/sub', "{$jail}/anc_base/v2/top/real_dist/sub");
         $AncBase = new class ('cache-jail/anc_base/top/sub/link_dist', precompressed: false, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/anc_base/top/sub/link_dist/';
            }
         };
         $AB1 = $serve($AncBase, 'sub/app.css');
         $change('rename("{$argv[1]}/anc_base/top", "{$argv[1]}/anc_base/v2/old_top"); symlink("{$argv[1]}/anc_base/v2/old_top", "{$argv[1]}/anc_base/top");');
         $AB2 = $serve($AncBase, 'sub/app.css');

         // R4-H2 + R5-L4: Relative '..' symlink climbing to $root AND climbing above $root into a strict ancestor ($baseDir === $root)
         mkdir("{$jail}/dotdot/statics", recursive: true);
         mkdir("{$jail}/dotdot/v2/statics", recursive: true);
         file_put_contents("{$jail}/dotdot/statics/real.css", '<?php echo "secret";');
         link("{$jail}/dotdot/statics/real.css", "{$jail}/dotdot/v2/statics/config.php");
         symlink('real.css', "{$jail}/dotdot/statics/hop.txt");
         symlink('../statics/hop.txt', "{$jail}/dotdot/statics/link.css");
         symlink('config.php', "{$jail}/dotdot/v2/statics/hop.txt");
         $DotDot = new class ('cache-jail/dotdot/statics', precompressed: false, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/dotdot/statics/';
            }
         };
         $DD1 = $serve($DotDot, 'link.css');
         $change('rename("{$argv[1]}/dotdot/statics", "{$argv[1]}/dotdot/v2/new_jail"); symlink("{$argv[1]}/dotdot/v2/new_jail", "{$argv[1]}/dotdot/statics");');
         $DD2 = $serve($DotDot, 'link.css');

         mkdir("{$jail}/dotdot_anc/parent/statics", recursive: true);
         mkdir("{$jail}/dotdot_anc/v2/parent/statics", recursive: true);
         file_put_contents("{$jail}/dotdot_anc/parent/statics/real.css", '<?php echo "anc";');
         link("{$jail}/dotdot_anc/parent/statics/real.css", "{$jail}/dotdot_anc/v2/parent/statics/config.php");
         symlink('real.css', "{$jail}/dotdot_anc/parent/statics/hop.txt");
         symlink('../../parent/statics/hop.txt', "{$jail}/dotdot_anc/parent/statics/link.css");
         symlink('config.php', "{$jail}/dotdot_anc/v2/parent/statics/hop.txt");
         $DotDotAnc = new class ('cache-jail/dotdot_anc/parent/statics', precompressed: false, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/dotdot_anc/parent/statics/';
            }
         };
         $DDA1 = $serve($DotDotAnc, 'link.css');
         $change('rename("{$argv[1]}/dotdot_anc/parent", "{$argv[1]}/dotdot_anc/v2/old_parent"); symlink("{$argv[1]}/dotdot_anc/v2/old_parent", "{$argv[1]}/dotdot_anc/parent");');
         $DDA2 = $serve($DotDotAnc, 'link.css');

         // R5-H1 + R6-L3: Deterministic same-second symlink target swap (ctime mirrored via ReflectionProperty so wall-clock tick never masks R5-H1)
         mkdir("{$jail}/tgt_pin", recursive: true);
         file_put_contents("{$jail}/tgt_pin/real.css", '<?php echo "tgt1";');
         symlink('real.css', "{$jail}/tgt_pin/link.css");
         file_put_contents("{$jail}/tgt_pin/real2.css", '<?php echo "tgt2";');
         symlink('real2.css', "{$jail}/tgt_pin/hop2.txt");
         symlink('hop2.txt', "{$jail}/tgt_pin/chain.css");
         $TgtPin = new class ('cache-jail/tgt_pin', precompressed: false, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/tgt_pin/';
            }
         };
         $CacheProp = new ReflectionProperty(Files::class, 'cache');
         $TP1 = $serve($TgtPin, 'link.css');
         $TPC1 = $serve($TgtPin, 'chain.css');
         $change(
            'rename("{$argv[1]}/tgt_pin/real.css", "{$argv[2]}/secret_tgt1.php"); symlink("{$argv[2]}/secret_tgt1.php", "{$argv[1]}/tgt_pin/real.css");'
            . 'rename("{$argv[1]}/tgt_pin/real2.css", "{$argv[2]}/secret_tgt2.php"); symlink("{$argv[2]}/secret_tgt2.php", "{$argv[1]}/tgt_pin/real2.css");'
         );
         clearstatcache();
         $tpStat1 = stat("{$jail}/tgt_pin/link.css");
         $tpStat2 = stat("{$jail}/tgt_pin/chain.css");
         $tpMirrored = false;
         if ($tpStat1 !== false && $tpStat2 !== false) {
            $tpMap = $CacheProp->getValue($TgtPin);
            $tpMap['link.css']['ctime'] = $tpStat1[10];
            $tpMap['chain.css']['ctime'] = $tpStat2[10];
            $CacheProp->setValue($TgtPin, $tpMap);
            $tpMirrored = true;
         }
         $TP2 = $serve($TgtPin, 'link.css');
         $TPC2 = $serve($TgtPin, 'chain.css');

         // R4-M2 + R5-M1: Fast-path real-directory jail root swap (symlink swap, parent-dir swap, real-dir swap) & root swap with hardlinked symlink
         mkdir("{$jail}/real_root", recursive: true);
         mkdir("{$outside}/real_root_v2", recursive: true);
         file_put_contents("{$jail}/real_root/top.js", 'top-raw');
         file_put_contents("{$jail}/real_root/top.js.br", 'top-br-v1');
         touch("{$jail}/real_root/top.js", $t0);
         touch("{$jail}/real_root/top.js.br", $t0);
         link("{$jail}/real_root/top.js", "{$outside}/real_root_v2/top.js");
         $RealRoot = new class ('cache-jail/real_root', precompressed: true, maxMemory: 65_536, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/real_root/';
            }
         };
         $RR1 = $serve($RealRoot, 'top.js', 'br');
         $change('rename("{$argv[1]}/real_root", "{$argv[2]}/real_root_v1"); symlink("{$argv[2]}/real_root_v2", "{$argv[1]}/real_root");');
         $RR2 = $serve($RealRoot, 'top.js', 'identity');
         $RR3 = $serve($RealRoot, 'top.js', 'br');

         mkdir("{$jail}/p_swap/parent/statics", recursive: true);
         mkdir("{$outside}/p_swap_v2/statics", recursive: true);
         file_put_contents("{$jail}/p_swap/parent/statics/top.js", 'pswap-raw');
         file_put_contents("{$jail}/p_swap/parent/statics/top.js.br", 'pswap-br-v1');
         touch("{$jail}/p_swap/parent/statics/top.js", $t0);
         touch("{$jail}/p_swap/parent/statics/top.js.br", $t0);
         link("{$jail}/p_swap/parent/statics/top.js", "{$outside}/p_swap_v2/statics/top.js");
         $PSwap = new class ('cache-jail/p_swap/parent/statics', precompressed: true, maxMemory: 65_536, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/p_swap/parent/statics/';
            }
         };
         $PS1 = $serve($PSwap, 'top.js', 'br');
         $change('rename("{$argv[1]}/p_swap/parent", "{$argv[2]}/p_swap_v1"); symlink("{$argv[2]}/p_swap_v2", "{$argv[1]}/p_swap/parent");');
         $PS2 = $serve($PSwap, 'top.js', 'identity');
         $PS3 = $serve($PSwap, 'top.js', 'br');

         mkdir("{$jail}/rd_swap/statics", recursive: true);
         mkdir("{$jail}/rd_swap/statics_v2", recursive: true);
         file_put_contents("{$jail}/rd_swap/statics/top.js", 'rd-raw');
         file_put_contents("{$jail}/rd_swap/statics/top.js.br", 'rd-br-v1');
         touch("{$jail}/rd_swap/statics/top.js", $t0);
         touch("{$jail}/rd_swap/statics/top.js.br", $t0);
         link("{$jail}/rd_swap/statics/top.js", "{$jail}/rd_swap/statics_v2/top.js");
         $RDSwap = new class ('cache-jail/rd_swap/statics', precompressed: true, maxMemory: 65_536, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/rd_swap/statics/';
            }
         };
         $RD1 = $serve($RDSwap, 'top.js', 'br');
         $change('rename("{$argv[1]}/rd_swap/statics", "{$argv[1]}/rd_swap/statics_v1"); rename("{$argv[1]}/rd_swap/statics_v2", "{$argv[1]}/rd_swap/statics");');
         $RD2 = $serve($RDSwap, 'top.js', 'identity');
         $RD3 = $serve($RDSwap, 'top.js', 'br');

         // Defense-in-depth root swap integration check ($WR1..$WR3 + $RW1/$RW2 below independently pin R5-M1 walk() $root; $TP/$TPC pin R5-H1)
         mkdir("{$jail}/root_sym/statics", recursive: true);
         mkdir("{$outside}/root_sym_v2", recursive: true);
         file_put_contents("{$jail}/root_sym/statics/real.css", '<?php echo "rs";');
         symlink('real.css', "{$jail}/root_sym/statics/link.css");
         link("{$jail}/root_sym/statics/link.css", "{$outside}/root_sym_v2/link.css");
         link("{$jail}/root_sym/statics/real.css", "{$outside}/root_sym_secret.php");
         symlink("{$outside}/root_sym_secret.php", "{$outside}/root_sym_v2/real.css");
         $RootSym = new class ('cache-jail/root_sym/statics', precompressed: false, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/root_sym/statics/';
            }
         };
         $RS1 = $serve($RootSym, 'link.css');
         $change('rename("{$argv[1]}/root_sym/statics", "{$argv[2]}/root_sym_v1"); symlink("{$argv[2]}/root_sym_v2", "{$argv[1]}/root_sym/statics");');
         $RS2 = $serve($RootSym, 'link.css');

         // R6-L5: Warm verify() pin for R5-M1 walk() $root (v2 keeps identical hardlinked real.css & link.css so R5-H1 does NOT mask R5-M1)
         mkdir("{$jail}/root_warm/statics", recursive: true);
         mkdir("{$jail}/root_warm/statics_v2", recursive: true);
         file_put_contents("{$jail}/root_warm/statics/real.css", '/* rw-disk */');
         symlink('real.css', "{$jail}/root_warm/statics/link.css");
         link("{$jail}/root_warm/statics/real.css", "{$jail}/root_warm/statics_v2/real.css");
         link("{$jail}/root_warm/statics/link.css", "{$jail}/root_warm/statics_v2/link.css");
         $RootWarm = new class ('cache-jail/root_warm/statics', precompressed: false, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/root_warm/statics/';
            }
         };
         $RW1 = $serve($RootWarm, 'link.css');
         $rwMap = $CacheProp->getValue($RootWarm);
         $rwMap['link.css']['body'] = '/* rw-cached */';
         $CacheProp->setValue($RootWarm, $rwMap);
         $change('rename("{$argv[1]}/root_warm/statics", "{$argv[1]}/root_warm/statics_v1"); rename("{$argv[1]}/root_warm/statics_v2", "{$argv[1]}/root_warm/statics");');
         $RW2 = $serve($RootWarm, 'link.css');

         mkdir("{$jail}/walk_root/statics", recursive: true);
         mkdir("{$jail}/walk_root/statics_v2", recursive: true);
         file_put_contents("{$jail}/walk_root/statics/real.js", 'wr-raw');
         symlink('real.js', "{$jail}/walk_root/statics/top.js");
         file_put_contents("{$jail}/walk_root/statics/top.js.br", 'wr-br-v1');
         touch("{$jail}/walk_root/statics/real.js", $t0);
         touch("{$jail}/walk_root/statics/top.js.br", $t0);
         link("{$jail}/walk_root/statics/real.js", "{$jail}/walk_root/statics_v2/real.js");
         link("{$jail}/walk_root/statics/top.js", "{$jail}/walk_root/statics_v2/top.js");
         $WalkRoot = new class ('cache-jail/walk_root/statics', precompressed: true, maxMemory: 65_536, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/walk_root/statics/';
            }
         };
         $WR1 = $serve($WalkRoot, 'top.js', 'br');
         $change('rename("{$argv[1]}/walk_root/statics", "{$argv[1]}/walk_root/statics_v1"); rename("{$argv[1]}/walk_root/statics_v2", "{$argv[1]}/walk_root/statics");');
         $WR2 = $serve($WalkRoot, 'top.js', 'identity');
         $WR3 = $serve($WalkRoot, 'top.js', 'br');

         // R4-M3: Deterministic same-second inode-reuse pin for leaf & ancestor linkSize/readlink() verification
         mkdir("{$jail}/inoreuse/sub", recursive: true);
         file_put_contents("{$jail}/inoreuse/sub/data.txt", 'plain-ino');
         link("{$jail}/inoreuse/sub/data.txt", "{$jail}/inoreuse/sub/conf.php");
         symlink('sub/data.txt', "{$jail}/inoreuse/leaf.txt");
         symlink('sub/data.txt', "{$jail}/inoreuse/hop_ino.txt");
         symlink('hop_ino.txt', "{$jail}/inoreuse/chain_ino.txt");
         $InoReuse = new class ('cache-jail/inoreuse', precompressed: false, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/inoreuse/';
            }
         };
         $IRLeaf1 = $serve($InoReuse, 'leaf.txt');
         $IRChain1 = $serve($InoReuse, 'chain_ino.txt');
         $change('unlink("{$argv[1]}/inoreuse/leaf.txt"); symlink("sub/conf.php", "{$argv[1]}/inoreuse/leaf.txt"); unlink("{$argv[1]}/inoreuse/hop_ino.txt"); symlink("sub/conf.php", "{$argv[1]}/inoreuse/hop_ino.txt");');
         $cacheMap = $CacheProp->getValue($InoReuse);
         clearstatcache();
         $newLeafStat = lstat("{$jail}/inoreuse/leaf.txt");
         $newHopStat = lstat("{$jail}/inoreuse/hop_ino.txt");
         $mirrored = false;
         if ($newLeafStat !== false && $newHopStat !== false) {
            // Mirror dev/ino/mode/mtime/ctime (exact same-second inode reuse, same 12B target len) while keeping old linkTarget -> only readlink() catches it
            $cacheMap['leaf.txt']['linkDev'] = $newLeafStat[0];
            $cacheMap['leaf.txt']['linkIno'] = $newLeafStat[1];
            $cacheMap['leaf.txt']['linkMode'] = $newLeafStat[2];
            $cacheMap['leaf.txt']['linkMtime'] = $newLeafStat[9];
            $cacheMap['leaf.txt']['linkCtime'] = $newLeafStat[10];
            $hopKey = "{$jail}/inoreuse/hop_ino.txt";
            $cacheMap['chain_ino.txt']['ancestors'][$hopKey][1] = $newHopStat[0];
            $cacheMap['chain_ino.txt']['ancestors'][$hopKey][2] = $newHopStat[1];
            $cacheMap['chain_ino.txt']['ancestors'][$hopKey][3] = $newHopStat[2];
            $cacheMap['chain_ino.txt']['ancestors'][$hopKey][5] = $newHopStat[9];
            $cacheMap['chain_ino.txt']['ancestors'][$hopKey][6] = $newHopStat[10];
            $CacheProp->setValue($InoReuse, $cacheMap);
            $mirrored = true;
         }
         $IRLeaf2 = $serve($InoReuse, 'leaf.txt');
         $IRChain2 = $serve($InoReuse, 'chain_ino.txt');

         // Sidecar variant drift recovery (single-hop, R4-L1 multi-hop, R5-L1 symlinked base '..', R5-L2 terminal .php) & R4-L2/R5-L3/R5-L5 cold admit recovery
         file_put_contents("{$jail}/side_rec.js", 'side-raw');
         file_put_contents("{$outside}/side_br_payload", 'SIDE-BR-OK');
         touch("{$jail}/side_rec.js", $t0);
         touch("{$outside}/side_br_payload", $t0);
         symlink("{$outside}/side_br_payload", "{$jail}/side_rec.js.br");
         $SideRec1 = $serve($Strict, 'side_rec.js', 'br');
         $change('unlink("{$argv[1]}/side_rec.js.br"); link("{$argv[2]}/side_br_payload", "{$argv[1]}/side_rec.js.br");');
         $SideRec2 = $serve($Strict, 'side_rec.js', 'br');

         file_put_contents("{$jail}/side_hop.js", 'hop-raw');
         link("{$outside}/side_br_payload", "{$jail}/valid_hop.br");
         touch("{$jail}/side_hop.js", $t0);
         touch("{$jail}/valid_hop.br", $t0);
         symlink("{$outside}/side_br_payload", "{$jail}/side_hop_mid.br");
         symlink('side_hop_mid.br', "{$jail}/side_hop.js.br");
         $SideHop1 = $serve($Strict, 'side_hop.js', 'br');
         $change('symlink("valid_hop.br", "{$argv[1]}/side_hop_mid.next"); rename("{$argv[1]}/side_hop_mid.next", "{$argv[1]}/side_hop_mid.br");');
         $SideHop2 = $serve($Strict, 'side_hop.js', 'br');

         mkdir("{$jail}/sym_side/releases/v1", recursive: true);
         file_put_contents("{$jail}/sym_side/releases/v1/app.js", 'sym-raw');
         link("{$outside}/side_br_payload", "{$jail}/sym_side/releases/v1/valid.br");
         touch("{$jail}/sym_side/releases/v1/app.js", $t0);
         symlink("{$outside}/side_br_payload", "{$jail}/sym_side/releases/v1/mid.br");
         symlink('../v1/mid.br', "{$jail}/sym_side/releases/v1/app.js.br");
         symlink('releases/v1', "{$jail}/sym_side/current");
         $SymSide = new class ('cache-jail/sym_side/current', precompressed: true, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/sym_side/current/';
            }
         };
         $SymSide1 = $serve($SymSide, 'app.js', 'br');
         $change('symlink("valid.br", "{$argv[1]}/sym_side/releases/v1/mid.next"); rename("{$argv[1]}/sym_side/releases/v1/mid.next", "{$argv[1]}/sym_side/releases/v1/mid.br");');
         $SymSide2 = $serve($SymSide, 'app.js', 'br');

         file_put_contents("{$jail}/php_side.js", 'php-side-raw');
         file_put_contents("{$jail}/bad_side.php", 'PHP-SIDE-OK');
         link("{$jail}/bad_side.php", "{$jail}/valid_php_side.br");
         touch("{$jail}/php_side.js", $t0);
         touch("{$jail}/bad_side.php", $t0);
         symlink('bad_side.php', "{$jail}/php_side.js.br");
         $PhpSide1 = $serve($Strict, 'php_side.js', 'br');
         $change('symlink("valid_php_side.br", "{$argv[1]}/bad_side.next"); rename("{$argv[1]}/bad_side.next", "{$argv[1]}/bad_side.php");');
         clearstatcache();
         $phpSideStat = stat("{$jail}/php_side.js.br");
         $phpSideMirrored = false;
         if ($phpSideStat !== false) {
            $psMap = $CacheProp->getValue($Strict);
            $psMap['php_side.js']['codings']['br']['ctime'] = $phpSideStat[10];
            $CacheProp->setValue($Strict, $psMap);
            $phpSideMirrored = true;
         }
         $PhpSide2 = $serve($Strict, 'php_side.js', 'br');

         // R6-L1: record() '..'-popped ancestor pinning on refused sidecar symlink
         mkdir("{$jail}/rec_dd/a/b/statics", recursive: true);
         mkdir("{$jail}/rec_dd/a/c", recursive: true);
         mkdir("{$jail}/rec_dd/x", recursive: true);
         file_put_contents("{$jail}/rec_dd/a/b/statics/app.js", 'rec-dd-raw');
         file_put_contents("{$jail}/rec_dd/a/b/statics/good.br", 'REC-DD-BR-OK');
         link("{$jail}/rec_dd/a/b/statics/good.br", "{$jail}/rec_dd/a/c/good.br");
         touch("{$jail}/rec_dd/a/b/statics/app.js", $t0);
         touch("{$jail}/rec_dd/a/b/statics/good.br", $t0);
         symlink('../../c/good.br', "{$jail}/rec_dd/a/b/statics/app.js.br");
         $RecDD = new class ('cache-jail/rec_dd/a/b/statics', precompressed: true, maxMemory: 65_536, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/rec_dd/a/b/statics/';
            }
         };
         $RecDD1 = $serve($RecDD, 'app.js', 'br');
         $change('rename("{$argv[1]}/rec_dd/a/b", "{$argv[1]}/rec_dd/x/b"); symlink("{$argv[1]}/rec_dd/x/b", "{$argv[1]}/rec_dd/a/b"); symlink("b/statics", "{$argv[1]}/rec_dd/x/c");');
         $RecDD2 = $serve($RecDD, 'app.js', 'br');

         // R6-L2: admit() refusal recovery when a strict ancestor of $base is moved and symlinked back
         mkdir("{$jail}/anc_rec/parent/statics", recursive: true);
         mkdir("{$jail}/anc_rec/outside", recursive: true);
         mkdir("{$jail}/anc_rec/v2", recursive: true);
         file_put_contents("{$jail}/anc_rec/parent/statics/secret.css", '/* anc-rec */');
         link("{$jail}/anc_rec/parent/statics/secret.css", "{$jail}/anc_rec/outside/secret.css");
         symlink('../../outside/secret.css', "{$jail}/anc_rec/parent/statics/app.css");
         $AncRec = new class ('cache-jail/anc_rec/parent/statics', precompressed: false, maxMemory: 0, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/anc_rec/parent/statics/';
            }
         };
         $AncRec1 = $serve($AncRec, 'app.css');
         $change('rename("{$argv[1]}/anc_rec/parent", "{$argv[1]}/anc_rec/v2/old_parent"); symlink("{$argv[1]}/anc_rec/v2/old_parent", "{$argv[1]}/anc_rec/parent"); symlink("old_parent/statics", "{$argv[1]}/anc_rec/v2/outside");');
         $AncRec2 = $serve($AncRec, 'app.css');

         file_put_contents("{$outside}/cold_reg.css", '/* cold-reg */');
         symlink("{$outside}/cold_reg.css", "{$jail}/cold_reg.css");
         $ColdReg1 = $serve($Strict, 'cold_reg.css');
         $change('unlink("{$argv[1]}/cold_reg.css"); link("{$argv[2]}/cold_reg.css", "{$argv[1]}/cold_reg.css");');
         $ColdReg2 = $serve($Strict, 'cold_reg.css');

         mkdir("{$jail}/cold_sub", recursive: true);
         symlink("{$outside}/cold_reg.css", "{$jail}/cold_sub/cold_reg.css");
         $ColdSub1 = $serve($Strict, 'cold_sub/cold_reg.css');
         $change('unlink("{$argv[1]}/cold_sub/cold_reg.css"); link("{$argv[2]}/cold_reg.css", "{$argv[1]}/cold_sub/cold_reg.css");');
         $ColdSub2 = $serve($Strict, 'cold_sub/cold_reg.css');

         link("{$outside}/cold_reg.css", "{$jail}/valid_rec.css");
         symlink("{$outside}/cold_reg.css", "{$jail}/alias_rec.css");
         $AliasRec1 = $serve($Strict, 'alias_rec.css');
         $change('symlink("valid_rec.css", "{$argv[1]}/alias_rec.next"); rename("{$argv[1]}/alias_rec.next", "{$argv[1]}/alias_rec.css");');
         $AliasRec2 = $serve($Strict, 'alias_rec.css');

         // R6-L4 + R7-L3: admit() cold live-walk '..' (crossing outside $liveRoot and re-entering via '..') and absolute-symlink target branches
         symlink("{$outside}/cold_reg.css", "{$jail}/cold_sub/dotdot_rec.css");
         $DotDotRec1 = $serve($Strict, 'cold_sub/dotdot_rec.css');
         $change('symlink("{$argv[2]}/../cache-jail/valid_rec.css", "{$argv[1]}/cold_sub/dotdot_rec.next"); rename("{$argv[1]}/cold_sub/dotdot_rec.next", "{$argv[1]}/cold_sub/dotdot_rec.css");');
         $DotDotRec2 = $serve($Strict, 'cold_sub/dotdot_rec.css');

         symlink("{$outside}/cold_reg.css", "{$jail}/abs_rec.css");
         $AbsRec1 = $serve($Strict, 'abs_rec.css');
         $change('symlink("{$argv[1]}/valid_rec.css", "{$argv[1]}/abs_rec.next"); rename("{$argv[1]}/abs_rec.next", "{$argv[1]}/abs_rec.css");');
         $AbsRec2 = $serve($Strict, 'abs_rec.css');

         symlink($outside, "{$jail}/dir_rec");
         $DirRec1 = $serve($Strict, 'dir_rec/cold_reg.css');
         $change('unlink("{$argv[1]}/dir_rec"); mkdir("{$argv[1]}/dir_rec", 0755); link("{$argv[2]}/cold_reg.css", "{$argv[1]}/dir_rec/cold_reg.css");');
         $DirRec2 = $serve($Strict, 'dir_rec/cold_reg.css');

         yield assert(
            assertion: $Anc1 !== false && $Anc1->Body->raw === '/* nested */' && $Anc2 === false
               && $LinkSub1 !== false && $LinkSub1->Body->raw === '/* real */' && $LinkSub2 === false
               && $AliasDir1 !== false && $AliasDir1->Body->raw === '/* item */' && $AliasDir2 === false && $AliasDir3 === false
               && $ChainDir1 !== false && $ChainDir1->Body->raw === '/* chain */' && $ChainDir2 === false
               && $ChainPhp1 !== false && $ChainPhp1->Body->raw === 'plain-data' && $ChainPhp2 === false
               && $ColdPhp1 !== false && $ColdPhp1->Body->raw === 'plain-data' && $ColdPhp2 === false
               && $MB1Raw !== false && $MB1Raw->Body->raw === '/* v1-secret */'
               && $MB1Br !== false && $MB1Br->Body->raw === 'br-v1-secret'
               && $MB2Raw === false && $MB2Br === false
               && $MBCold1 !== false && $MBCold1->Body->raw === '/* v1-secret */' && $MBCold2 === false
               && $NC1 !== false && $NC1->Body->raw === '/* noncan */' && $NC2 === false
               && $AB1 !== false && $AB1->Body->raw === '/* anc-base */' && $AB2 === false
               && $DD1 !== false && $DD1->Body->raw === '<?php echo "secret";' && $DD2 === false
               && $DDA1 !== false && $DDA1->Body->raw === '<?php echo "anc";' && $DDA2 === false
               && $tpMirrored === true
               && $TP1 !== false && $TP1->Body->raw === '<?php echo "tgt1";' && $TP2 === false
               && $TPC1 !== false && $TPC1->Body->raw === '<?php echo "tgt2";' && $TPC2 === false
               && $RR1 !== false && $RR1->Body->raw === 'top-br-v1'
               && $RR2 !== false && $RR2->Body->raw === 'top-raw' && $RR2->Header->get('Vary') === ''
               && $RR3 !== false && $RR3->Body->raw === 'top-raw' && $RR3->Header->get('Content-Encoding') === ''
               && $PS1 !== false && $PS1->Body->raw === 'pswap-br-v1'
               && $PS2 !== false && $PS2->Body->raw === 'pswap-raw' && $PS2->Header->get('Vary') === ''
               && $PS3 !== false && $PS3->Body->raw === 'pswap-raw' && $PS3->Header->get('Content-Encoding') === ''
               && $RD1 !== false && $RD1->Body->raw === 'rd-br-v1'
               && $RD2 !== false && $RD2->Body->raw === 'rd-raw' && $RD2->Header->get('Vary') === ''
               && $RD3 !== false && $RD3->Body->raw === 'rd-raw' && $RD3->Header->get('Content-Encoding') === ''
               && $RS1 !== false && $RS1->Body->raw === '<?php echo "rs";' && $RS2 === false
               && $RW1 !== false && $RW1->Body->raw === '/* rw-disk */'
               && $RW2 !== false && $RW2->Body->raw === '/* rw-disk */'
               && $WR1 !== false && $WR1->Body->raw === 'wr-br-v1'
               && $WR2 !== false && $WR2->Body->raw === 'wr-raw' && $WR2->Header->get('Vary') === ''
               && $WR3 !== false && $WR3->Body->raw === 'wr-raw' && $WR3->Header->get('Content-Encoding') === ''
               && $mirrored === true
               && $IRLeaf1 !== false && $IRLeaf1->Body->raw === 'plain-ino' && $IRLeaf2 === false
               && $IRChain1 !== false && $IRChain1->Body->raw === 'plain-ino' && $IRChain2 === false
               && $SideRec1 !== false && $SideRec1->Body->raw === 'side-raw' && $SideRec1->Header->get('Content-Encoding') === ''
               && $SideRec2 !== false && $SideRec2->Body->raw === 'SIDE-BR-OK' && $SideRec2->Header->get('Content-Encoding') === 'br'
               && $SideHop1 !== false && $SideHop1->Body->raw === 'hop-raw' && $SideHop1->Header->get('Content-Encoding') === ''
               && $SideHop2 !== false && $SideHop2->Body->raw === 'SIDE-BR-OK' && $SideHop2->Header->get('Content-Encoding') === 'br'
               && $SymSide1 !== false && $SymSide1->Body->raw === 'sym-raw' && $SymSide1->Header->get('Content-Encoding') === ''
               && $SymSide2 !== false && $SymSide2->Body->raw === 'SIDE-BR-OK' && $SymSide2->Header->get('Content-Encoding') === 'br'
               && $phpSideMirrored === true
               && $PhpSide1 !== false && $PhpSide1->Body->raw === 'php-side-raw' && $PhpSide1->Header->get('Content-Encoding') === ''
               && $PhpSide2 !== false && $PhpSide2->Body->raw === 'PHP-SIDE-OK' && $PhpSide2->Header->get('Content-Encoding') === 'br'
               && $RecDD1 !== false && $RecDD1->Body->raw === 'rec-dd-raw' && $RecDD1->Header->get('Content-Encoding') === ''
               && $RecDD2 !== false && $RecDD2->Body->raw === 'REC-DD-BR-OK' && $RecDD2->Header->get('Content-Encoding') === 'br'
               && $AncRec1 === false && $AncRec2 !== false && $AncRec2->Body->raw === '/* anc-rec */'
               && $ColdReg1 === false && $ColdReg2 !== false && $ColdReg2->Body->raw === '/* cold-reg */'
               && $ColdSub1 === false && $ColdSub2 !== false && $ColdSub2->Body->raw === '/* cold-reg */'
               && $AliasRec1 === false && $AliasRec2 !== false && $AliasRec2->Body->raw === '/* cold-reg */'
               && $DotDotRec1 === false && $DotDotRec2 !== false && $DotDotRec2->Body->raw === '/* cold-reg */'
               && $AbsRec1 === false && $AbsRec2 !== false && $AbsRec2->Body->raw === '/* cold-reg */'
               && $DirRec1 === false && $DirRec2 !== false && $DirRec2->Body->raw === '/* cold-reg */',
            description: 'Cache verify() and live admit() walk reject all ancestor/base/dotdot/target/chain/inode-reuse escapes (warm & cold) and recover drifted sidecars and hardlinked replacements'
         );

         // @ 6: Byte accounting invariant under repeated sidecar invalidations (no double subtraction / negative cachedBytes)
         file_put_contents("{$jail}/acct.js", str_repeat('a', 30));
         file_put_contents("{$jail}/acct.js.br", str_repeat('1', 25));
         touch("{$jail}/acct.js", $t0);
         touch("{$jail}/acct.js.br", $t0);

         $Acct = new class ('cache-jail', precompressed: true, maxMemory: 60, maxFileSize: 60, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         $BytesProp = new ReflectionProperty(Files::class, 'cachedBytes');
         $serve($Acct, 'acct.js', 'br');
         for ($i = 2; $i <= 5; $i++) {
            file_put_contents("{$jail}/acct.js.br.tmp", str_repeat((string) $i, 25));
            touch("{$jail}/acct.js.br.tmp", $t0 + $i);
            rename("{$jail}/acct.js.br.tmp", "{$jail}/acct.js.br");
            $serve($Acct, 'acct.js', 'br');
         }
         $bytesAfterCycles = $BytesProp->getValue($Acct);

         yield assert(
            assertion: $bytesAfterCycles === 25,
            description: 'cachedBytes stays exact (never double-subtracted or negative) across repeated sidecar invalidations'
         );

         // @ 7: Lazy sidecar fill validates empty/stale & Vary; lazy raw fill detects primary drift
         file_put_contents("{$jail}/lazy.js", 'raw-v1');
         file_put_contents("{$jail}/lazy.js.br", 'br-v1');
         touch("{$jail}/lazy.js", $t0);
         touch("{$jail}/lazy.js.br", $t0);

         $Lazy = new class ('cache-jail', precompressed: true, maxMemory: 4096, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         // Prime raw body + usable sidecar metadata (body=null)
         $L1 = $serve($Lazy, 'lazy.js', 'identity');
         // Truncate sidecar to 0 bytes within revalidate window -> lazy fill must reject empty sidecar & omit Vary
         file_put_contents("{$jail}/lazy.js.br", '');
         touch("{$jail}/lazy.js.br", $t0);
         $L2 = $serve($Lazy, 'lazy.js', 'br');

         // Non-empty sidecar backdated older than primary -> lazy fill must reject stale mtime & omit Vary
         file_put_contents("{$jail}/stale.js", 'stale-raw-v1');
         file_put_contents("{$jail}/stale.js.br", 'stale-br-v1');
         touch("{$jail}/stale.js", $t0);
         touch("{$jail}/stale.js.br", $t0);
         $S1 = $serve($Lazy, 'stale.js', 'identity');
         touch("{$jail}/stale.js.br", $t0 - 10);
         $S2 = $serve($Lazy, 'stale.js', 'br');

         // Prime br body (raw body=null), mutate raw file within revalidate window -> lazy raw fill must detect drift & serve v2
         file_put_contents("{$jail}/drift.js", 'drift-raw-v1');
         file_put_contents("{$jail}/drift.js.br", 'drift-br-v1');
         touch("{$jail}/drift.js", $t0);
         touch("{$jail}/drift.js.br", $t0);
         $D1 = $serve($Lazy, 'drift.js', 'br');
         file_put_contents("{$jail}/drift.js.tmp", 'drift-raw-v2');
         touch("{$jail}/drift.js.tmp", $t0 + 10);
         rename("{$jail}/drift.js.tmp", "{$jail}/drift.js");
         $D2 = $serve($Lazy, 'drift.js', 'identity');
         $D3 = $serve($Lazy, 'drift.js', 'br');

         // Lazy raw-body fill with hardlinked primary across repointed in-jail directory symlink must detect ancestor drift
         mkdir("{$jail}/relA", recursive: true);
         mkdir("{$jail}/relB", recursive: true);
         file_put_contents("{$jail}/relA/shared.js", 'shared-raw');
         file_put_contents("{$jail}/relA/shared.js.br", 'shared-br-relA');
         touch("{$jail}/relA/shared.js", $t0);
         touch("{$jail}/relA/shared.js.br", $t0);
         link("{$jail}/relA/shared.js", "{$jail}/relB/shared.js");
         symlink('relA', "{$jail}/cur_rel");
         $Rel1 = $serve($Lazy, 'cur_rel/shared.js', 'br');
         $change('symlink("relB", "{$argv[1]}/cur_rel.next"); rename("{$argv[1]}/cur_rel.next", "{$argv[1]}/cur_rel");');
         $Rel2 = $serve($Lazy, 'cur_rel/shared.js', 'identity');
         $Rel3 = $serve($Lazy, 'cur_rel/shared.js', 'br');

         yield assert(
            assertion: $L1 !== false && $L1->Body->raw === 'raw-v1' && $L1->Header->get('Vary') === 'Accept-Encoding'
               && $L2 !== false && $L2->Body->raw === 'raw-v1' && $L2->Header->get('Content-Encoding') === '' && $L2->Header->get('Vary') === ''
               && $S1 !== false && $S1->Body->raw === 'stale-raw-v1' && $S1->Header->get('Vary') === 'Accept-Encoding'
               && $S2 !== false && $S2->Body->raw === 'stale-raw-v1' && $S2->Header->get('Content-Encoding') === '' && $S2->Header->get('Vary') === ''
               && $D1 !== false && $D1->Body->raw === 'drift-br-v1'
               && $D2 !== false && $D2->Body->raw === 'drift-raw-v2'
               && $D3 !== false && $D3->Body->raw === 'drift-raw-v2' && $D3->Header->get('Content-Encoding') === ''
               && $Rel1 !== false && $Rel1->Body->raw === 'shared-br-relA' && $Rel1->Header->get('Content-Encoding') === 'br'
               && $Rel2 !== false && $Rel2->Body->raw === 'shared-raw' && $Rel2->Header->get('Vary') === ''
               && $Rel3 !== false && $Rel3->Body->raw === 'shared-raw' && $Rel3->Header->get('Content-Encoding') === '',
            description: 'Lazy sidecar fill re-checks empty/stale mtime and Vary; lazy raw fill detects file and ancestor-symlink drift and evicts stale variants'
         );

         // @ 8: Per-variant checkedAt prevents br traffic from starving gzip revalidation, and MRU checkedAt writeback persists throttling
         file_put_contents("{$jail}/dual.js", 'dual-raw');
         file_put_contents("{$jail}/dual.js.br", 'dual-br-v1');
         file_put_contents("{$jail}/dual.js.gz", 'dual-gz-v1');
         touch("{$jail}/dual.js", $t0);
         touch("{$jail}/dual.js.br", $t0);
         touch("{$jail}/dual.js.gz", $t0);

         $Dual = new class ('cache-jail', precompressed: true, maxMemory: 4096, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         $G1 = $serve($Dual, 'dual.js', 'gzip');
         $B1 = $serve($Dual, 'dual.js', 'br');
         file_put_contents("{$jail}/dual.js.gz.tmp", 'dual-gz-v2');
         touch("{$jail}/dual.js.gz.tmp", $t0);
         rename("{$jail}/dual.js.gz.tmp", "{$jail}/dual.js.gz");
         // Expire primary + br + gzip deterministically (immune to CI scheduling jitter)
         $dualMap = $CacheProp->getValue($Dual);
         $expiredAt = $dualMap['dual.js']['checkedAt'] - 60_000_000_001;
         $dualMap['dual.js']['checkedAt'] = $expiredAt;
         $dualMap['dual.js']['codings']['br']['checkedAt'] = $expiredAt;
         $dualMap['dual.js']['codings']['gzip']['checkedAt'] = $expiredAt;
         $CacheProp->setValue($Dual, $dualMap);
         // Refresh primary + br only; gzip must still expire on its own checkedAt
         $B2 = $serve($Dual, 'dual.js', 'br');
         // Immediately mutate br on disk: MRU $updated writeback must keep br throttled for the renewed 60s window
         file_put_contents("{$jail}/dual.js.br.tmp", 'dual-br-v2');
         touch("{$jail}/dual.js.br.tmp", $t0);
         rename("{$jail}/dual.js.br.tmp", "{$jail}/dual.js.br");
         $B3 = $serve($Dual, 'dual.js', 'br');
         $G2 = $serve($Dual, 'dual.js', 'gzip');

         // R6-M3: Deterministic pin (revalidate: 60.0 + backdated gzip checkedAt=0) so $mustCheckPrimary stays false regardless of proc_open latency
         mkdir("{$jail}/dual_anc/relA", recursive: true);
         mkdir("{$outside}/dual_anc_out", recursive: true);
         file_put_contents("{$jail}/dual_anc/relA/app.js", 'da-raw');
         file_put_contents("{$jail}/dual_anc/relA/app.js.br", 'da-br-v1');
         file_put_contents("{$jail}/dual_anc/relA/app.js.gz", 'da-gz-v1');
         touch("{$jail}/dual_anc/relA/app.js", $t0);
         touch("{$jail}/dual_anc/relA/app.js.br", $t0);
         touch("{$jail}/dual_anc/relA/app.js.gz", $t0);
         link("{$jail}/dual_anc/relA/app.js.gz", "{$outside}/dual_anc_out/app.js.gz");
         symlink('relA', "{$jail}/dual_anc/cur");
         $DualAnc = new class ('cache-jail', precompressed: true, maxMemory: 4096, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         $DA1 = $serve($DualAnc, 'dual_anc/cur/app.js', 'gzip');
         $serve($DualAnc, 'dual_anc/cur/app.js', 'br');
         $daMap = $CacheProp->getValue($DualAnc);
         $daMap['dual_anc/cur/app.js']['codings']['gzip']['checkedAt'] = $daMap['dual_anc/cur/app.js']['checkedAt'] - 60_000_000_001;
         $CacheProp->setValue($DualAnc, $daMap);
         $change('symlink("{$argv[2]}/dual_anc_out", "{$argv[1]}/dual_anc/cur.next"); rename("{$argv[1]}/dual_anc/cur.next", "{$argv[1]}/dual_anc/cur");');
         $DA2 = $serve($DualAnc, 'dual_anc/cur/app.js', 'gzip');

         // R6-M2: Pin verify() ancestor-dedup exact tuple equality ($verified[$dir] === $expected)
         mkdir("{$jail}/tup/sub", recursive: true);
         file_put_contents("{$jail}/tup/sub/app.js", 'tup-raw-A');
         file_put_contents("{$jail}/tup/sub/app.js.br", 'tup-br-A');
         file_put_contents("{$outside}/tup_secret.php", 'TUP-SECRET');
         symlink("{$outside}/tup_secret.php", "{$jail}/tup/sub/app.js.gz");
         touch("{$jail}/tup/sub/app.js", $t0);
         touch("{$jail}/tup/sub/app.js.br", $t0);
         touch("{$outside}/tup_secret.php", $t0);
         $Tup = new class ('cache-jail', precompressed: true, maxMemory: 4096, maxFileSize: 1024, revalidate: 0.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         $Tup1 = $serve($Tup, 'tup/sub/app.js', 'br');
         clearstatcache();
         $tupGzLstat = lstat("{$jail}/tup/sub/app.js.gz");
         $tupGzStat = stat("{$jail}/tup/sub/app.js.gz");
         $tupSubKey = realpath("{$jail}/tup/sub");
         $tupMap = $CacheProp->getValue($Tup);
         $tupInjected = false;
         if (
            $tupGzLstat !== false
            && $tupGzStat !== false
            && $tupSubKey !== false
            && isSet($tupMap['tup/sub/app.js']['ancestors'][$tupSubKey]) === true
         ) {
            $tupMap['tup/sub/app.js']['codings']['gzip'] = [
               'present' => true,
               'usable' => true,
               'dev' => $tupGzStat['dev'],
               'ino' => $tupGzStat['ino'],
               'mode' => $tupGzStat['mode'],
               'size' => $tupGzStat['size'],
               'mtime' => $tupGzStat['mtime'],
               'ctime' => $tupGzStat['ctime'],
               'isLink' => true,
               'linkDev' => $tupGzLstat[0],
               'linkIno' => $tupGzLstat[1],
               'linkMode' => $tupGzLstat[2],
               'linkSize' => $tupGzLstat[7],
               'linkMtime' => $tupGzLstat[9],
               'linkCtime' => $tupGzLstat[10],
               'linkTarget' => "{$outside}/tup_secret.php",
               'ancestors' => [
                  $tupSubKey => [true, 0, 0, 0120777, 4, 0, 0, 'relB'],
               ],
               'checkedAt' => 0,
               'body' => 'TUP-SECRET',
            ];
            $CacheProp->setValue($Tup, $tupMap);
            $tupInjected = true;
         }
         $Tup2 = $serve($Tup, 'tup/sub/app.js', 'gzip');

         // R6-M1: Lazy sidecar fills ($variant === null and $variant['body'] === null) under revalidate > 0 evict entry when live $sideAncestors contradicts $entry['ancestors']
         mkdir("{$jail}/side_drift/v1", recursive: true);
         mkdir("{$jail}/side_drift/v2", recursive: true);
         file_put_contents("{$jail}/side_drift/v1/app.js", 'sd-raw-v1');
         file_put_contents("{$jail}/side_drift/v1/app.js.br", 'sd-br-v1');
         file_put_contents("{$jail}/side_drift/v2/app.js.gz", 'sd-gz-v2-orphan');
         file_put_contents("{$jail}/side_drift/v2/app.js.br", 'sd-br-v2-orphan');
         file_put_contents("{$jail}/side_drift/v2/secret.php", '<?php 1;');
         symlink('secret.php', "{$jail}/side_drift/v2/app.js");
         touch("{$jail}/side_drift/v1/app.js", $t0);
         touch("{$jail}/side_drift/v1/app.js.br", $t0);
         touch("{$jail}/side_drift/v2/app.js.gz", $t0 + 10);
         touch("{$jail}/side_drift/v2/app.js.br", $t0 + 10);
         $SDNull = new class ('cache-jail/side_drift/v1', precompressed: true, maxMemory: 4096, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/side_drift/v1/';
            }
         };
         $SDBody = new class ('cache-jail/side_drift/v1', precompressed: true, maxMemory: 4096, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/side_drift/v1/';
            }
         };
         $SDN1 = $serve($SDNull, 'app.js', 'br');
         $SDB1 = $serve($SDBody, 'app.js', 'identity');
         $change('rename("{$argv[1]}/side_drift/v1", "{$argv[1]}/side_drift/v1_old"); rename("{$argv[1]}/side_drift/v2", "{$argv[1]}/side_drift/v1");');
         $SDN2 = $serve($SDNull, 'app.js', 'gzip');
         $SDB2 = $serve($SDBody, 'app.js', 'br');
         // R7-L4: confirm drifted entries were evicted (never served stale v1 bytes on follow-up requests)
         $SDN3 = $serve($SDNull, 'app.js', 'br');
         $SDB3 = $serve($SDBody, 'app.js', 'identity');

         // R7-M1: Disjoint $base-ancestor swap (symlink -> real dir above $base) on lazy sidecar fill must still detect primary drift & evict
         mkdir("{$jail}/sd_dis/v1/public", recursive: true);
         mkdir("{$jail}/sd_dis/v2/public", recursive: true);
         file_put_contents("{$jail}/sd_dis/v1/public/app.js", 'sdd-raw-v1');
         file_put_contents("{$jail}/sd_dis/v1/public/app.js.br", 'sdd-br-v1');
         file_put_contents("{$jail}/sd_dis/v2/public/secret.php", '<?php 1;');
         symlink('secret.php', "{$jail}/sd_dis/v2/public/app.js");
         file_put_contents("{$jail}/sd_dis/v2/public/app.js.gz", 'sdd-gz-v2-orphan');
         touch("{$jail}/sd_dis/v1/public/app.js", $t0);
         touch("{$jail}/sd_dis/v1/public/app.js.br", $t0);
         touch("{$jail}/sd_dis/v2/public/app.js.gz", $t0 + 10);
         symlink('v1', "{$jail}/sd_dis/site");
         $SDDis = new class ('cache-jail/sd_dis/site/public', precompressed: true, maxMemory: 4096, maxFileSize: 1024, revalidate: 60.0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/sd_dis/site/public/';
            }
         };
         $SDD1 = $serve($SDDis, 'app.js', 'br');
         $change('unlink("{$argv[1]}/sd_dis/site"); rename("{$argv[1]}/sd_dis/v2", "{$argv[1]}/sd_dis/site");');
         $SDD2 = $serve($SDDis, 'app.js', 'gzip');
         $SDD3 = $serve($SDDis, 'app.js', 'br');

         yield assert(
            assertion: $G1 !== false && $G1->Body->raw === 'dual-gz-v1'
               && $B1 !== false && $B1->Body->raw === 'dual-br-v1'
               && $B2 !== false && $B2->Body->raw === 'dual-br-v1'
               && $B3 !== false && $B3->Body->raw === 'dual-br-v1'
               && $G2 !== false && $G2->Body->raw === 'dual-gz-v2'
               && $DA1 !== false && $DA1->Body->raw === 'da-gz-v1' && $DA1->Header->get('Content-Encoding') === 'gzip'
               && $DA2 === false
               && $tupInjected === true
               && $Tup1 !== false && $Tup1->Body->raw === 'tup-br-A' && $Tup1->Header->get('Content-Encoding') === 'br'
               && $Tup2 !== false && $Tup2->Body->raw === 'tup-raw-A' && $Tup2->Header->get('Content-Encoding') === ''
               && $SDN1 !== false && $SDN1->Body->raw === 'sd-br-v1' && $SDN1->Header->get('Content-Encoding') === 'br'
               && $SDN2 === false && $SDN3 === false
               && $SDB1 !== false && $SDB1->Body->raw === 'sd-raw-v1' && $SDB1->Header->get('Vary') === 'Accept-Encoding'
               && $SDB2 === false && $SDB3 === false
               && $SDD1 !== false && $SDD1->Body->raw === 'sdd-br-v1' && $SDD1->Header->get('Content-Encoding') === 'br'
               && $SDD2 === false && $SDD3 === false,
            description: 'Each precompressed coding variant tracks checkedAt independently, persists MRU revalidation timestamps, verifies shared ancestors (including exact tuple equality), and rejects drifted lazy sidecars'
         );

         // @ 9: weigh() bounds: maxMemory: 0 does not retain weighed entries, <=128B keys are cached, >128B skipped, 65th element dropped, excess semicolons bounded
         $WeighedProp = new ReflectionProperty(Files::class, 'weighed');
         $UncachedPre = new class ('cache-jail', precompressed: true, maxMemory: 0) extends Files {
            public string $base {
               get => __DIR__ . '/cache-jail/';
            }
         };
         $serve($UncachedPre, 'dual.js', 'br');
         $uncachedWeighed = $WeighedProp->getValue($UncachedPre);

         $pad64 = str_repeat('x,', 64);
         $exact65 = "{$pad64}br";
         $Exact65Res = $serve($Dual, 'dual.js', $exact65);
         $semis = str_repeat(';', 256);
         $semiFlood = "br{$semis}";
         $SemiRes = $serve($Dual, 'dual.js', $semiFlood);
         $dualWeighed = $WeighedProp->getValue($Dual);

         yield assert(
            assertion: $uncachedWeighed === []
               && isset($dualWeighed['br']) === true
               && strlen($exact65) > 128
               && isset($dualWeighed[$exact65]) === false
               && isset($dualWeighed[$semiFlood]) === false
               && $Exact65Res !== false && $Exact65Res->Body->raw === 'dual-raw' && $Exact65Res->Header->get('Content-Encoding') === ''
               && $SemiRes !== false && $SemiRes->Body->raw === 'dual-raw' && $SemiRes->Header->get('Content-Encoding') === '',
            description: 'weigh() memoizes short keys only when maxMemory > 0, drops the 65th element tail, and rejects extra semicolon parameters in bounded work'
         );
      }
      finally {
         $remove($jail);
         $remove($outside);
      }
   }
);
