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


use const BOOTGLY_PROJECT;
use const PATHINFO_EXTENSION;
use const PHP_INT_MAX;
use function array_key_first;
use function array_key_last;
use function array_pop;
use function array_reverse;
use function arsort;
use function clearstatcache;
use function count;
use function dirname;
use function explode;
use function fclose;
use function fopen;
use function fstat;
use function hrtime;
use function in_array;
use function intdiv;
use function is_finite;
use function is_nan;
use function lstat;
use function ltrim;
use function max;
use function pathinfo;
use function preg_match;
use function rawurldecode;
use function readlink;
use function realpath;
use function rtrim;
use function stat;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use Bootgly\ABI\Code\__String\Path;
use Bootgly\ABI\IO\FS\File;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * Inline file serving shared by the Web platform asset handlers (`SPA`,
 * `Statics`): the one media-type map and the one jailed read-and-send
 * routine.
 *
 * Two steps, so a handler can decide between them:
 *
 *   $file = $Files->resolve($param);           // null → refused (404)
 *   $Files->serve($file, $Response, $cache);   // false → nothing to serve
 *
 * ! Refusals: dotfile segments (`.env`, `.git/config`) — except a first
 *   `.well-known` segment (RFC 8615) —, PHP sources (`.php`, `.phtml`,
 *   `.pht`, `.phar`, `.php<N>`, `.phps`), judged on the real target of a
 *   symlink, and names the core `File` would convert to `<name>.php` /
 *   `<name>/index.php` — a public folder never hands out server-side code.
 *   Other server-side leftovers (`.inc`, `.bak`) are the deployer's call:
 *   keep them out of the public folder.
 *
 * ! Memory & Live disk: cacheable asset representations (`<= maxFileSize`)
 *   are kept in a bounded per-worker LRU map (`maxMemory`, 16 MiB default;
 *   `0` disables caching) and served without re-opening or reading the
 *   file on repeat hits. By default (`revalidate: 0.0`), every cache hit
 *   validates the cached entry against disk via `lstat()` (`dev`, `ino`,
 *   `mode`, `size`, `mtime`, `ctime`; symlinks also validate their target
 *   `stat()` and `readlink()`), plus every traversed ancestor folder and
 *   intermediate symlink hop captured during admission, so replacements (`mv`), removals, symlink
 *   chain swaps and stale sidecars are noticed on the next request. In a
 *   server, hits of the same event loop wakeup share one check of those
 *   ancestor folders and hops, never for more than 1 ms; the file and its
 *   sidecars are checked on every hit. The bytes sent are therefore always
 *   the ones on disk; what can come up to 1 ms late is how an unchanged file
 *   is judged after a folder or hop on its path was replaced: its refusal
 *   (the path now leaves the jail or ends in a PHP source) or its media
 *   type. Setting `revalidate > 0` shares no check and throttles those
 *   `lstat()` checks per entry and per pre-compressed sidecar variant via
 *   monotonic `hrtime()` and allows up to that many seconds before disk
 *   changes are observed. Every cache miss
 *   falls back to full `admit()` resolution and opened-handle jail
 *   validation. PHP caches `realpath()` per process: a name whose file,
 *   target, folder or jail was replaced since it was cached is resolved
 *   afresh before it is judged. The jail lives in the project's folder as
 *   resolved when the project boots: a `current` release symlink above the
 *   project root is not followed by a request.
 *
 * ! Trust: the jail judges the disk as each request finds it. It does not
 *   defend against someone who can write to the folder while the worker
 *   reads it: renaming a folder on the path in that instant can still lead
 *   the read out of the jail (PHP has no `openat()`). Keep the folder
 *   writable only by your build or deploy.
 *
 * ! Pre-compressed sidecars (`precompressed: true`): `<name>.br` and
 *   `<name>.gz` next to a file are sent in its place when the request's
 *   `Accept-Encoding` accepts their coding — never compressed or written
 *   here. A sidecar is sent as the file itself, with its media type: enable
 *   it only on a folder your build alone writes, and replace a sidecar
 *   atomically (write a temporary name, then rename it) — one still being
 *   written can be sent truncated (not cached on size mismatch).
 */
class Files
{
   // * Config
   /** Project directory (relative to the project root) that jails the files. */
   public private(set) string $path;
   /**
    * Whether `serve()` sends the pre-compressed sidecar of a file
    * (`<name>.br`, `<name>.gz`, see `CODINGS`) that the request's
    * `Accept-Encoding` accepts, instead of the file itself.
    */
   public private(set) bool $precompressed;
   /** Maximum per-worker cache budget in bytes (`0` disables in-memory caching). */
   public private(set) int $maxMemory;
   /** Maximum single representation size in bytes eligible for caching (`0` disables caching). */
   public private(set) int $maxFileSize;
   /** Disk revalidation interval in seconds (`0.0` runs `lstat()` on every cache hit). */
   public private(set) float $revalidate;

   // * Metadata
   /** Absolute jail directory, with a trailing slash. */
   public string $base {
      get => BOOTGLY_PROJECT->path . "{$this->path}/";
   }
   /**
    * Media type by lowercase file extension. An extension not listed here is
    * served as `application/octet-stream` (nosniff-safe).
    *
    * @var array<string,string>
    */
   public const array TYPES = [
      'avif' => 'image/avif',
      'css' => 'text/css; charset=UTF-8',
      'gif' => 'image/gif',
      'htm' => 'text/html; charset=UTF-8',
      'html' => 'text/html; charset=UTF-8',
      'ico' => 'image/x-icon',
      'jpeg' => 'image/jpeg',
      'jpg' => 'image/jpeg',
      'js' => 'text/javascript; charset=UTF-8',
      'json' => 'application/json',
      'map' => 'application/json',
      'mjs' => 'text/javascript; charset=UTF-8',
      'mp4' => 'video/mp4',
      'otf' => 'font/otf',
      'pdf' => 'application/pdf',
      'png' => 'image/png',
      'svg' => 'image/svg+xml',
      'ttf' => 'font/ttf',
      'txt' => 'text/plain; charset=UTF-8',
      'wasm' => 'application/wasm',
      'webm' => 'video/webm',
      'webmanifest' => 'application/manifest+json',
      'webp' => 'image/webp',
      'woff' => 'font/woff',
      'woff2' => 'font/woff2',
      'xml' => 'application/xml; charset=UTF-8'
   ];
   /**
    * Content coding → suffix of its pre-compressed sidecar, in server
    * preference order: when the client weighs two codings equally, the
    * first one listed here is sent.
    *
    * @var array<string,string>
    */
   public const array CODINGS = [
      'br' => '.br',
      'gzip' => '.gz'
   ];
   /** Longest time one verification of the ancestor folders is reused, in nanoseconds (1 ms). */
   private const int ANCESTRY_LIMIT_NS = 1_000_000;
   private const int WEIGH_CACHE_LIMIT = 64;
   private const int WEIGH_KEY_MAX_LENGTH = 128;
   private const int WEIGH_ELEMENTS_LIMIT = 64;
   /**
    * Bounded per-worker LRU file cache keyed by normalized relative name.
    *
    * @var array<string,array{
    *    present:bool,
    *    usable:bool,
    *    dev:int,
    *    ino:int,
    *    mode:int,
    *    size:int,
    *    mtime:int,
    *    ctime:int,
    *    isLink:bool,
    *    linkDev:int,
    *    linkIno:int,
    *    linkMode:int,
    *    linkSize:int,
    *    linkMtime:int,
    *    linkCtime:int,
    *    linkTarget:null|string,
    *    ancestors:array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>,
    *    type:string,
    *    body:null|string,
    *    bytes:int,
    *    checkedAt:int,
    *    codings:array<string,array{
    *       present:bool,
    *       usable:bool,
    *       dev:int,
    *       ino:int,
    *       mode:int,
    *       size:int,
    *       mtime:int,
    *       ctime:int,
    *       isLink:bool,
    *       linkDev:int,
    *       linkIno:int,
    *       linkMode:int,
    *       linkSize:int,
    *       linkMtime:int,
    *       linkCtime:int,
    *       linkTarget:null|string,
    *       ancestors:array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>,
    *       checkedAt:int,
    *       body:null|string
    *    }>
    * }>
    */
   private array $cache = [];
   private int $cachedBytes = 0;
   private int $revalidateNs = 0;
   /** @var array<string,array{0:array<string,float>,1:float}> */
   private array $weighed = [];
   /**
    * Ancestor folders and symlink hops verified since the last event loop wakeup.
    *
    * @var array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>
    */
   private array $ancestry = [];
   /** Wakeup stamp (`wakeNS`) `$ancestry` belongs to (`0` with no loop, or before its first wakeup). */
   private int $ancestryWake = 0;
   /** Monotonic nanoseconds when `$ancestry` was started. */
   private int $ancestryNS = 0;


   /**
    * @param string $path Project directory (relative to the project root) that jails the files.
    * @param bool $precompressed Send the pre-compressed sidecar (`<name>.br`, `<name>.gz`) the request accepts.
    * @param int $maxMemory Per-worker memory cache budget in bytes (`0` disables memory caching).
    * @param int $maxFileSize Maximum single representation size in bytes eligible for caching (`0` disables caching).
    * @param float $revalidate Disk `lstat()` interval in seconds (`0.0` revalidates on every cache hit).
    */
   public function __construct (
      string $path = 'statics',
      bool $precompressed = false,
      int $maxMemory = 16_777_216,
      int $maxFileSize = 524_288,
      float $revalidate = 0.0
   )
   {
      $maxMemory = $maxMemory > 0 ? $maxMemory : 0;
      $maxFileSize = $maxFileSize > 0 ? $maxFileSize : 0;
      if ($maxMemory === 0 || $maxFileSize === 0) {
         $maxMemory = 0;
         $maxFileSize = 0;
      }
      else if ($maxFileSize > $maxMemory) {
         $maxFileSize = $maxMemory;
      }
      $maxRevalidate = intdiv(PHP_INT_MAX, 1_000_000_000);
      if (is_nan($revalidate) === true || $revalidate <= 0.0) {
         $revalidate = 0.0;
         $revalidateNs = 0;
      }
      else if (is_finite($revalidate) === false || $revalidate >= $maxRevalidate) {
         $revalidateNs = PHP_INT_MAX;
      }
      else {
         $revalidateNs = max(1, (int) ($revalidate * 1_000_000_000));
      }

      // * Config
      $this->path = $path;
      $this->precompressed = $precompressed;
      $this->maxMemory = $maxMemory;
      $this->maxFileSize = $maxFileSize;
      $this->revalidate = $revalidate;

      // * Metadata
      $this->revalidateNs = $revalidateNs;
   }

   /**
    * Drop all cached file entries, memoized encoding weights and verified folders held by this worker.
    */
   public function flush (): void
   {
      $this->cache = [];
      $this->cachedBytes = 0;
      $this->weighed = [];
      $this->ancestry = [];
   }

   /**
    * Resolve a requested name — the catch-all route param exactly as the
    * router hands it, still percent-encoded — into a clean name relative to
    * the jail.
    *
    * Decodes once (`a%20b.png` → `a b.png`), normalizes separators and
    * `.`/`..` segments, and refuses an empty name, a null byte, an absolute
    * path, a name that normalizes to the jail itself (`./`, `a/../`) and any
    * dotfile segment of the normalized name — except a first `.well-known`
    * segment (RFC 8615): `.well-known/security.txt` resolves,
    * `.well-known/.env` does not.
    *
    * @param string $file The raw (percent-encoded) requested name.
    *
    * @return null|string The resolved name, or null when it is refused.
    */
   public function resolve (string $file): null|string
   {
      // ! One percent-decoding pass — the router keeps the raw request path
      $file = rawurldecode($file);

      // ? Empty, null bytes and absolute paths — before normalizing
      if ($file === '' || str_contains($file, "\0") === true || $file[0] === '/' || $file[0] === '\\') {
         return null;
      }

      // ! Separators unified, `.`/`..` collapsed
      $file = Path::normalize($file);

      // ? Nothing left (`..`, `./`, `a/../`) — the jail itself is not a file
      if ($file === '' || $file[0] === '/') {
         return null;
      }

      // ? A dotfile is never served: `.env`, `.git/config`, `.aws/credentials`
      //   — only a first `.well-known` segment is public (RFC 8615)
      foreach (explode('/', $file) as $index => $segment) {
         if (str_starts_with($segment, '.') === true && ($index > 0 || $segment !== '.well-known')) {
            return null;
         }
      }

      // :
      return $file;
   }

   /**
    * Serve one resolved name inline: jailed under `path`, typed by the
    * extension of its real target (a symlink is judged by the file it
    * points to), with the given `Cache-Control`.
    *
    * The name is not decoded again — pass what `resolve()` returned (or a
    * configured name). Nothing is written to the Response when the file is
    * a PHP source, missing, not a regular file, unreadable or outside the
    * jail. The file is read through one handle opened on its resolved path
    * and checked to be the file the name leads to on disk: a name — its
    * target, a folder on its path or the jail itself — replaced since PHP
    * cached its resolution is resolved afresh and judged by what it leads
    * to now; one that still does not lead to the opened file is refused.
    * A writer of the folder can still race these checks (see the class
    * notes on trust). A HEAD request gets the same headers and no body (the
    * encoder drops it). A `Range` field is not honored: the answer is always
    * the whole representation.
    *
    * With `precompressed`, the sidecar `<name>.br` or `<name>.gz` is sent
    * instead when the request's `Accept-Encoding` accepts its coding — the
    * highest weight wins, a tie goes to the order of `CODINGS`, and a coding
    * weighed below `identity` (when the field weighs it, by name or through
    * `*`) loses to the file — and the sidecar is usable: a regular file of
    * the jail, not empty, that is not a PHP source (the rules of the file
    * itself) and at least as new as the file (mtime, whole seconds). It
    * keeps the file's `Content-Type` and adds `Content-Encoding`; a sidecar
    * that cannot be read whole (a read error, or a size other than the one
    * it had when opened) falls back to the file. Every response for a file
    * with a usable sidecar, the file itself included, carries
    * `Vary: Accept-Encoding`.
    *
    * @param string $file The resolved name, relative to the jail.
    * @param Response $Response The Response to fill.
    * @param string $cache The Cache-Control header value.
    *
    * @return false|Response The sent Response, or false when there is nothing to serve.
    */
   public function serve (string $file, Response $Response, string $cache): false|Response
   {
      $caching = $this->maxMemory > 0;
      $base = $this->base;

      // @ Fast cache-hit path (validates against disk per $revalidate)
      if ($caching === true && isSet($this->cache[$file]) === true) {
         $entry = $this->cache[$file];
         $nowNs = $this->revalidateNs > 0 ? (int) hrtime(true) : 0;
         $mustCheckPrimary = $this->revalidateNs === 0 || ($nowNs - $entry['checkedAt']) >= $this->revalidateNs;
         $statCleared = false;

         if ($mustCheckPrimary === true) {
            clearstatcache();
            $statCleared = true;
         }

         if ($mustCheckPrimary === false || $this->verify("{$base}{$file}", $entry) === true) {
            $verifiedAncestors = $mustCheckPrimary === true ? $entry['ancestors'] : [];
            $coding = null;
            $varied = false;
            $contents = false;
            $dirty = false;
            $updated = false;
            $drifted = false;

            if ($mustCheckPrimary === true && $this->revalidateNs > 0) {
               $entry['checkedAt'] = $nowNs;
               $updated = true;
            }

            if ($this->precompressed === true) {
               $accept = (string) $Response->Request?->Header->get('Accept-Encoding');
               [$weights, $identity] = $this->weighed[$accept] ?? $this->weigh($accept);

               foreach ($weights as $candidate => $weight) {
                  if ($varied === true && ($weight <= 0.0 || $weight < $identity)) {
                     break;
                  }

                  $suffix = self::CODINGS[$candidate];
                  $variant = $entry['codings'][$candidate] ?? null;

                  if ($variant !== null) {
                     $mustCheckVariant = $this->revalidateNs === 0
                        || ($nowNs - $variant['checkedAt']) >= $this->revalidateNs;

                     if ($mustCheckVariant === true) {
                        if ($statCleared === false) {
                           clearstatcache();
                           $statCleared = true;
                        }

                        if ($this->verify("{$base}{$file}{$suffix}", $variant, $verifiedAncestors) === false) {
                           clearstatcache(true);
                           unset($entry['codings'][$candidate]);
                           $variant = null;
                           $dirty = true;
                        }
                        else if ($this->revalidateNs > 0) {
                           $variant['checkedAt'] = $nowNs;
                           $entry['codings'][$candidate] = $variant;
                           $updated = true;
                        }
                     }
                  }

                  if ($variant === null) {
                     if ($statCleared === false) {
                        clearstatcache();
                        $statCleared = true;
                     }
                     $sidecar = $this->admit("{$file}{$suffix}");
                     if ($sidecar === null) {
                        $variant = $this->record(null, null, [], usable: false, checkedAt: $nowNs, probe: "{$base}{$file}{$suffix}");
                        $entry['codings'][$candidate] = $variant;
                        $dirty = true;
                        continue;
                     }

                     [$Sidecar, $sideStat, , $sideLstat, $sideAncestors, $sideLinkTarget] = $sidecar;
                     $sideDrifted = false;
                     foreach ($entry['ancestors'] as $dir => $expected) {
                        if (isSet($sideAncestors[$dir]) === true && $sideAncestors[$dir] !== $expected) {
                           $sideDrifted = true;
                           break;
                        }
                     }
                     if ($sideDrifted === false && $mustCheckPrimary === false) {
                        clearstatcache();
                        if ($this->verify("{$base}{$file}", $entry, $sideAncestors) === false) {
                           $sideDrifted = true;
                        }
                     }
                     if ($sideDrifted === true) {
                        fclose($Sidecar);
                        $this->evict($file);
                        clearstatcache(true);
                        $drifted = true;
                        break;
                     }

                     if ($sideStat['size'] === 0 || $sideStat['mtime'] < $entry['mtime']) {
                        fclose($Sidecar);
                        $variant = $this->record($sideStat, $sideLstat, $sideAncestors, usable: false, checkedAt: $nowNs, linkTarget: $sideLinkTarget);
                        $entry['codings'][$candidate] = $variant;
                        $dirty = true;
                        continue;
                     }

                     $varied = true;
                     $variant = $this->record($sideStat, $sideLstat, $sideAncestors, usable: true, checkedAt: $nowNs, linkTarget: $sideLinkTarget);
                     if ($weight <= 0.0 || $weight < $identity) {
                        fclose($Sidecar);
                        $entry['codings'][$candidate] = $variant;
                        $dirty = true;
                        continue;
                     }

                     $read = @stream_get_contents($Sidecar);
                     fclose($Sidecar);
                     if ($read !== false && strlen($read) === $sideStat['size']) {
                        $contents = $read;
                        $coding = $candidate;
                        if (strlen($read) <= $this->maxFileSize) {
                           $variant['body'] = $read;
                        }
                        $entry['codings'][$candidate] = $variant;
                        $dirty = true;
                        break;
                     }

                     $coding = null;
                     $contents = false;
                     break;
                  }

                  if ($variant['usable'] === false) {
                     continue;
                  }

                  if ($weight <= 0.0 || $weight < $identity) {
                     $varied = true;
                     continue;
                  }

                  if ($variant['body'] !== null) {
                     $varied = true;
                     $contents = $variant['body'];
                     $coding = $candidate;
                     break;
                  }

                  if ($statCleared === false) {
                     clearstatcache();
                     $statCleared = true;
                  }
                  $sidecar = $this->admit("{$file}{$suffix}");
                  if ($sidecar === null) {
                     $entry['codings'][$candidate] = $this->record(null, null, [], usable: false, checkedAt: $nowNs, probe: "{$base}{$file}{$suffix}");
                     $dirty = true;
                     continue;
                  }

                  [$Sidecar, $sideStat, , $sideLstat, $sideAncestors, $sideLinkTarget] = $sidecar;
                  $sideDrifted = false;
                  foreach ($entry['ancestors'] as $dir => $expected) {
                     if (isSet($sideAncestors[$dir]) === true && $sideAncestors[$dir] !== $expected) {
                        $sideDrifted = true;
                        break;
                     }
                  }
                  if ($sideDrifted === false && $mustCheckPrimary === false) {
                     clearstatcache();
                     if ($this->verify("{$base}{$file}", $entry, $sideAncestors) === false) {
                        $sideDrifted = true;
                     }
                  }
                  if ($sideDrifted === true) {
                     fclose($Sidecar);
                     $this->evict($file);
                     clearstatcache(true);
                     $drifted = true;
                     break;
                  }

                  if ($sideStat['size'] === 0 || $sideStat['mtime'] < $entry['mtime']) {
                     fclose($Sidecar);
                     $entry['codings'][$candidate] = $this->record($sideStat, $sideLstat, $sideAncestors, usable: false, checkedAt: $nowNs, linkTarget: $sideLinkTarget);
                     $dirty = true;
                     continue;
                  }

                  $varied = true;
                  $freshVariant = $this->record($sideStat, $sideLstat, $sideAncestors, usable: true, checkedAt: $nowNs, linkTarget: $sideLinkTarget);
                  $read = @stream_get_contents($Sidecar);
                  fclose($Sidecar);
                  if ($read !== false && strlen($read) === $sideStat['size']) {
                     $contents = $read;
                     $coding = $candidate;
                     if (strlen($read) <= $this->maxFileSize) {
                        $freshVariant['body'] = $read;
                     }
                     $entry['codings'][$candidate] = $freshVariant;
                     $dirty = true;
                     break;
                  }

                  unset($entry['codings'][$candidate]);
                  $dirty = true;
                  $coding = null;
                  $contents = false;
                  break;
               }
            }

            if ($drifted === false && $coding === null) {
               if ($entry['body'] !== null) {
                  $contents = $entry['body'];
               }
               else {
                  if ($statCleared === false) {
                     clearstatcache();
                     $statCleared = true;
                  }
                  $admitted = $this->admit($file);
                  if ($admitted === null) {
                     $this->evict($file);
                     return false;
                  }
                  [$Handler, $stat, $extension, $entryLstat, $ancestors, $entryLinkTarget] = $admitted;
                  $samePrimary = $stat['dev'] === $entry['dev']
                     && $stat['ino'] === $entry['ino']
                     && $stat['mode'] === $entry['mode']
                     && $stat['size'] === $entry['size']
                     && $stat['mtime'] === $entry['mtime']
                     && $stat['ctime'] === $entry['ctime']
                     && (self::TYPES[$extension] ?? 'application/octet-stream') === $entry['type']
                     && $ancestors === $entry['ancestors']
                     && ($entry['isLink'] === false
                        ? ($entryLstat[2] & 0170000) === 0100000
                        : (
                           $entryLstat[0] === $entry['linkDev']
                           && $entryLstat[1] === $entry['linkIno']
                           && $entryLstat[2] === $entry['linkMode']
                           && $entryLstat[7] === $entry['linkSize']
                           && $entryLstat[9] === $entry['linkMtime']
                           && $entryLstat[10] === $entry['linkCtime']
                           && $entryLinkTarget === $entry['linkTarget']
                        )
                     );

                  if ($samePrimary === false) {
                     fclose($Handler);
                     $this->evict($file);
                     clearstatcache(true);
                     $drifted = true;
                  }
                  else {
                     $contents = stream_get_contents($Handler);
                     fclose($Handler);
                     if ($contents === false) {
                        $this->evict($file);
                        return false;
                     }
                     if ($this->revalidateNs > 0) {
                        $entry['checkedAt'] = $nowNs;
                        $updated = true;
                     }
                     if (strlen($contents) === $stat['size'] && strlen($contents) <= $this->maxFileSize) {
                        $entry['body'] = $contents;
                        $dirty = true;
                     }
                  }
               }
            }

            if ($drifted === false) {
               if ($contents === false) {
                  $this->evict($file);
                  return false;
               }

               if ($dirty === true) {
                  $this->store($file, $entry, $coding);
               }
               else if (array_key_last($this->cache) !== $file) {
                  unset($this->cache[$file]);
                  $this->cache[$file] = $entry;
               }
               else if ($updated === true) {
                  $this->cache[$file] = $entry;
               }

               return $this->respond($Response, $entry['type'], $cache, $coding, $varied, $contents);
            }
         }
         else {
            // ? Disk state drifted: evict stale entry, drop PHP's realpath cache,
            //   and fall through to cold admission
            $this->evict($file);
            clearstatcache(true);
         }
      }

      // ! Fresh stats — PHP keeps the last stat()/lstat() of the process;
      //   its realpath cache stays (see admit())
      clearstatcache();

      // ! The file — jailed, a readable regular file, never a PHP source, open
      $admitted = $this->admit($file);

      // ? Missing, not a regular file, outside the jail, unreadable or a PHP source
      if ($admitted === null) {
         return false;
      }
      [$Handler, $stat, $extension, $entryLstat, $ancestors, $entryLinkTarget] = $admitted;

      $type = self::TYPES[$extension] ?? 'application/octet-stream';
      $Sidecar = null;
      $size = 0;
      $coding = null;
      $varied = false;
      $contents = false;
      $codings = [];
      $nowNs = ($caching === true && $this->revalidateNs > 0) ? (int) hrtime(true) : 0;

      try {
         // @ Pre-compressed sidecar the request accepts
         if ($this->precompressed === true) {
            $accept = (string) $Response->Request?->Header->get('Accept-Encoding');
            [$weights, $identity] = $this->weighed[$accept] ?? $this->weigh($accept);

            // @@ The first usable sidecar of an accepted coding is sent; any
            //    usable sidecar makes the representation vary
            foreach ($weights as $candidate => $weight) {
               if ($varied === true && ($weight <= 0.0 || $weight < $identity)) {
                  break;
               }

               $suffix = self::CODINGS[$candidate];
               $sidecar = $this->admit("{$file}{$suffix}");
               if ($sidecar === null) {
                  if ($caching === true) {
                     $codings[$candidate] = $this->record(null, null, [], usable: false, checkedAt: $nowNs, probe: "{$base}{$file}{$suffix}");
                  }
                  continue;
               }

               // ? Empty — never a br or gzip stream — or older than the file:
               //   stale, never sent
               if ($sidecar[1]['size'] === 0 || $sidecar[1]['mtime'] < $stat['mtime']) {
                  fclose($sidecar[0]);
                  if ($caching === true) {
                     $codings[$candidate] = $this->record($sidecar[1], $sidecar[3], $sidecar[4], usable: false, checkedAt: $nowNs, linkTarget: $sidecar[5]);
                  }
                  continue;
               }

               $varied = true;

               // ? Refused, or weighed below the file itself
               if ($weight <= 0.0 || $weight < $identity) {
                  fclose($sidecar[0]);
                  if ($caching === true) {
                     $codings[$candidate] = $this->record($sidecar[1], $sidecar[3], $sidecar[4], usable: true, checkedAt: $nowNs, linkTarget: $sidecar[5]);
                  }
                  continue;
               }

               // @ An accepted coding — this sidecar is the representation
               $Sidecar = $sidecar[0];
               $size = $sidecar[1]['size'];
               $coding = $candidate;
               if ($caching === true) {
                  $codings[$candidate] = $this->record($sidecar[1], $sidecar[3], $sidecar[4], usable: true, checkedAt: $nowNs, linkTarget: $sidecar[5]);
               }

               break;
            }
         }

         // @ The body — a sidecar that cannot be read whole (a read error, or
         //   a size other than the one it had when opened) falls back to the file
         if ($Sidecar !== null) {
            $contents = @stream_get_contents($Sidecar);
            if ($contents === false || strlen($contents) !== $size) {
               if ($coding !== null) {
                  unset($codings[$coding]);
               }
               $coding = null;
               $contents = false;
            }
         }
         if ($coding === null) {
            $contents = stream_get_contents($Handler);
         }
      }
      finally {
         fclose($Handler);
         if ($Sidecar !== null) {
            fclose($Sidecar);
         }
      }

      // ? Unreadable after all — nothing is written
      if ($contents === false) {
         return false;
      }

      if ($caching === true) {
         $body = null;
         if ($coding !== null) {
            if (isSet($codings[$coding]) === true && strlen($contents) <= $this->maxFileSize) {
               $codings[$coding]['body'] = $contents;
            }
         }
         else if (strlen($contents) === $stat['size'] && strlen($contents) <= $this->maxFileSize) {
            $body = $contents;
         }

         $entry = $this->record($stat, $entryLstat, $ancestors, usable: true, checkedAt: $nowNs, linkTarget: $entryLinkTarget);
         $entry['type'] = $type;
         $entry['body'] = $body;
         $entry['bytes'] = 0;
         $entry['codings'] = $codings;

         $this->store($file, $entry, $coding);
      }

      // :
      return $this->respond($Response, $type, $cache, $coding, $varied, $contents);
   }

   /**
    * Admit one name of the jail as a servable file and open it: a readable
    * regular file contained in the jail — a symlink judged by its real
    * target —, the exact name only (no `<name>.php` / `<name>/index.php`
    * conversion), never a PHP source, and the very file the name leads to
    * when opened.
    *
    * PHP caches `realpath()` per process for `realpath_cache_ttl`; `stat()`
    * does not use that cache. A name whose cached resolution no longer
    * leads where the name does — the name, its target, a folder on its path
    * or the jail itself was replaced since it was cached — is admitted again
    * with the cache dropped, once: judged by what the disk holds now. A name
    * whose cached resolution is still current is never re-judged, so a
    * refusal (out of the jail, a PHP source) costs no cache drop.
    *
    * @param string $name The name, relative to the jail.
    * @param bool $fresh Whether PHP's realpath cache was dropped for this admission.
    *
    * @return null|array{
    *    resource,
    *    array<int|string,int>,
    *    string,
    *    array<int|string,int>,
    *    array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>,
    *    null|string
    * } The open handle (the caller closes it), its fstat(), lowercase extension, leaf lstat(), verified ancestor folders and intermediate symlink hops, and leaf readlink() target (null for regular files), or null when refused.
    */
   private function admit (string $name, bool $fresh = false): null|array
   {
      // ! The file the name leads to now — by the disk, never by PHP's
      //   realpath cache
      $base = $this->base;
      $full = "{$base}{$name}";
      $named = @stat($full);

      // ? Missing
      if ($named === false) {
         return null;
      }

      $beforeLstat = @lstat($full);
      if ($beforeLstat === false) {
         return null;
      }

      // ! Jail — contained in the base, the exact file only
      $File = new File($full, base: $base);
      $File->convert = false;

      // ? Not a regular file, outside the jail or unreadable — judged afresh
      //   when the cached resolution that refused it leads elsewhere than the
      //   name (a symlink out of the jail, now a file of it)
      if ($File->readable === false) {
         if ($fresh === false) {
            $cached = realpath($full);
            $stale = $this->differ($cached, $named) === true;
            if ($stale === false) {
               $rootCheck = realpath($base);
               if ($rootCheck !== false) {
                  $baseDirCheck = rtrim($base, '/');
                  clearstatcache(false, $baseDirCheck);
                  clearstatcache(false, $rootCheck);
                  $liveBase = @stat($baseDirCheck);
                  $cachedBase = @lstat($rootCheck);
                  if (
                     $liveBase === false
                     || $cachedBase === false
                     || $liveBase[0] !== $cachedBase[0]
                     || $liveBase[1] !== $cachedBase[1]
                  ) {
                     $stale = true;
                  }
                  else if (
                     $cached !== false
                     && str_starts_with($cached, "{$rootCheck}/") === false
                     && ($named['mode'] & 0170000) === 0100000
                  ) {
                     $liveHops = 0;
                     $liveRoot = null;
                     if ($baseDirCheck[0] === '/') {
                        $baseCur = '/';
                        $baseStack = array_reverse(explode('/', ltrim($baseDirCheck, '/')));
                        $baseOk = true;
                        while ($baseStack !== []) {
                           $baseSeg = array_pop($baseStack);
                           if ($baseSeg === '' || $baseSeg === '.') {
                              continue;
                           }
                           if ($baseSeg === '..') {
                              $baseCur = dirname($baseCur);
                              continue;
                           }
                           $baseNext = $baseCur === '/' ? "/{$baseSeg}" : "{$baseCur}/{$baseSeg}";
                           clearstatcache(false, $baseNext);
                           $baseNode = @lstat($baseNext);
                           if ($baseNode === false) {
                              $baseOk = false;
                              break;
                           }
                           $baseType = $baseNode[2] & 0170000;
                           if ($baseType === 0120000) {
                              if (++$liveHops > 40) {
                                 $baseOk = false;
                                 break;
                              }
                              $baseTarget = @readlink($baseNext);
                              if ($baseTarget === false) {
                                 $baseOk = false;
                                 break;
                              }
                              if ($baseTarget[0] === '/') {
                                 $baseCur = '/';
                                 $baseTarget = ltrim($baseTarget, '/');
                              }
                              if ($baseTarget !== '') {
                                 foreach (array_reverse(explode('/', $baseTarget)) as $basePart) {
                                    $baseStack[] = $basePart;
                                 }
                              }
                              continue;
                           }
                           if ($baseType === 0040000) {
                              $baseCur = $baseNext;
                              continue;
                           }
                           $baseOk = false;
                           break;
                        }
                        if ($baseOk === true) {
                           $liveRoot = $baseCur;
                        }
                     }
                     if ($liveRoot !== null && $liveRoot !== '/') {
                        $liveCur = $liveRoot;
                        $liveStack = array_reverse(explode('/', $name));
                        $liveReached = false;
                        while ($liveStack !== []) {
                           $liveSeg = array_pop($liveStack);
                           if ($liveSeg === '' || $liveSeg === '.') {
                              continue;
                           }
                           if ($liveSeg === '..') {
                              $liveCur = dirname($liveCur);
                              $liveReached = false;
                              continue;
                           }
                           $liveNext = $liveCur === '/' ? "/{$liveSeg}" : "{$liveCur}/{$liveSeg}";
                           clearstatcache(false, $liveNext);
                           $liveNode = @lstat($liveNext);
                           if ($liveNode === false) {
                              $liveReached = false;
                              break;
                           }
                           $liveType = $liveNode[2] & 0170000;
                           if ($liveType === 0120000) {
                              if (++$liveHops > 40) {
                                 $liveReached = false;
                                 break;
                              }
                              $liveTarget = @readlink($liveNext);
                              if ($liveTarget === false) {
                                 $liveReached = false;
                                 break;
                              }
                              if ($liveTarget[0] === '/') {
                                 $liveCur = '/';
                                 $liveTarget = ltrim($liveTarget, '/');
                              }
                              if ($liveTarget !== '') {
                                 foreach (array_reverse(explode('/', $liveTarget)) as $livePart) {
                                    $liveStack[] = $livePart;
                                 }
                              }
                              $liveReached = false;
                              continue;
                           }
                           if ($liveType === 0040000) {
                              $liveCur = $liveNext;
                              $liveReached = false;
                              continue;
                           }
                           if ($liveType === 0100000 && $liveStack === []) {
                              $liveCur = $liveNext;
                              $liveReached = true;
                              break;
                           }
                           $liveReached = false;
                           break;
                        }
                        $stale = $liveReached === true && str_starts_with($liveCur, "{$liveRoot}/") === true;
                     }
                  }
               }
            }
            if ($stale === true) {
               clearstatcache(true);

               return $this->admit($name, fresh: true);
            }
         }

         return null;
      }

      // ! The real target — a resolved path has no symlink left for a later
      //   swap to redirect
      $path = realpath($File->file);
      $root = realpath($base);
      if ($path === false || $root === false || str_starts_with($path, "{$root}/") === false) {
         return null;
      }

      // ! One handle, opened without blocking: a name swapped for a FIFO
      //   cannot stall the worker
      $Handler = @fopen($path, 'rbn');

      // ? The cached target is gone (its release was pruned): judged afresh
      if ($Handler === false) {
         if ($fresh === false && $this->differ($path, $named) === true) {
            clearstatcache(true);

            return $this->admit($name, fresh: true);
         }

         return null;
      }

      // ? The opened file cannot be stat'ed
      $stat = @fstat($Handler);
      if ($stat === false) {
         fclose($Handler);

         return null;
      }

      // ! Still the regular file the name leads to: refresh stat/lstat for $full
      //   (without touching PHP's realpath cache), verify the name still leads to
      //   the opened file and its leaf lstat is unchanged, and capture every
      //   folder between the jail and it
      clearstatcache(false, $full);
      $entryLstat = @lstat($full);
      $link = @lstat($path);
      $moved = $entryLstat === false
         || $link === false
         || ($stat['mode'] & 0170000) !== 0100000
         || $named['dev'] !== $stat['dev'] || $named['ino'] !== $stat['ino']
         || $link['dev'] !== $stat['dev'] || $link['ino'] !== $stat['ino']
         || $entryLstat[0] !== $beforeLstat[0] || $entryLstat[1] !== $beforeLstat[1]
         || $entryLstat[2] !== $beforeLstat[2]
         || $entryLstat[9] !== $beforeLstat[9] || $entryLstat[10] !== $beforeLstat[10];

      $entryType = 0;
      $entryLinkTarget = null;
      if ($moved === false) {
         $entryType = $entryLstat[2] & 0170000;
         if ($entryType === 0100000) {
            $moved = $entryLstat[0] !== $stat['dev'] || $entryLstat[1] !== $stat['ino'];
         }
         else if ($entryType === 0120000) {
            $after = @stat($full);
            $rawTarget = @readlink($full);
            if ($rawTarget === false || $after === false || $after['dev'] !== $stat['dev'] || $after['ino'] !== $stat['ino']) {
               $moved = true;
            }
            else {
               $entryLinkTarget = $rawTarget;
            }
         }
         else {
            $moved = true;
         }
      }

      $ancestors = [];
      if ($moved === false) {
         $baseDir = rtrim($base, '/');
         // ? Fast path: top-level regular file directly under a real non-symlink jail root
         $tookFastPath = false;
         if (
            $baseDir === $root
            && $entryType === 0100000
            && str_contains($name, '/') === false
            && "{$root}/{$name}" === $path
         ) {
            clearstatcache(false, $baseDir);
            $baseNode = @lstat($baseDir);
            if ($baseNode !== false && ($baseNode[2] & 0170000) === 0040000) {
               $ancestors[$baseDir] = [false, $baseNode[0], $baseNode[1], $baseNode[2], 0, 0, 0, ''];
               $tookFastPath = true;
            }
         }

         if ($tookFastPath === false) {
            $walked = $this->walk($baseDir, $name, $root, $path, $stat);
            if ($walked === null) {
               $moved = true;
            }
            else {
               $ancestors = $walked;
            }
         }
      }

      // ? Replaced since PHP cached its resolution (the name, its target, a
      //   folder on it or the jail itself): judged again by the disk as it
      //   is now; replaced while being judged: refused
      if ($moved === true || $entryLstat === false) {
         fclose($Handler);

         if ($fresh === false) {
            clearstatcache(true);

            return $this->admit($name, fresh: true);
         }

         return null;
      }

      // ? PHP sources are server-side code, never a public file — judged on
      //   the real target, now known to be the file the name leads to, so
      //   `notes.txt -> config.php` is refused too
      $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
      if (
         str_starts_with($extension, 'php') === true
         || in_array($extension, ['phar', 'pht', 'phtml'], true) === true
      ) {
         fclose($Handler);

         return null;
      }

      // :
      return [$Handler, $stat, $extension, $entryLstat, $ancestors, $entryLinkTarget];
   }

   /**
    * Walk `$baseDir` (when symlinked or non-canonical) and `$name` live using
    * `lstat()` and `readlink()` (never PHP's `realpath` cache), verifying that
    * live expansion reaches `$root` and `$expectedPath` (`$expectedStat`)
    * inside `$root` and pinning `$root`, in-jail directories, `..`-popped
    * ancestors, intermediate symlink hops, and symlink-reached terminal regular
    * files for `verify()`.
    *
    * @param array<int|string,int> $expectedStat Opened handle fstat().
    *
    * @return null|array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>
    */
   private function walk (
      string $baseDir,
      string $name,
      string $root,
      string $expectedPath,
      array $expectedStat
   ): null|array
   {
      clearstatcache(false, $root);
      $rootNode = @lstat($root);
      if ($rootNode === false || ($rootNode[2] & 0170000) !== 0040000) {
         return null;
      }

      $ancestors = [];
      $hops = 0;
      if ($baseDir !== $root) {
         if ($baseDir === '' || $baseDir[0] !== '/') {
            return null;
         }

         $baseCur = '/';
         $baseDirs = [];
         $baseStack = array_reverse(explode('/', ltrim($baseDir, '/')));
         while ($baseStack !== []) {
            $segment = array_pop($baseStack);
            if ($segment === '' || $segment === '.') {
               continue;
            }
            if ($segment === '..') {
               if ($baseCur !== '/' && isSet($ancestors[$baseCur]) === false) {
                  if (isSet($baseDirs[$baseCur]) === true) {
                     $ancestors[$baseCur] = $baseDirs[$baseCur];
                  }
                  else {
                     clearstatcache(false, $baseCur);
                     $upNode = @lstat($baseCur);
                     if ($upNode === false || ($upNode[2] & 0170000) !== 0040000) {
                        return null;
                     }
                     $ancestors[$baseCur] = [false, $upNode[0], $upNode[1], $upNode[2], 0, 0, 0, ''];
                  }
               }
               $baseCur = dirname($baseCur);
               continue;
            }

            $next = $baseCur === '/' ? "/{$segment}" : "{$baseCur}/{$segment}";
            clearstatcache(false, $next);
            $node = @lstat($next);
            if ($node === false) {
               return null;
            }

            $nodeType = $node[2] & 0170000;
            if ($nodeType === 0120000) {
               if (++$hops > 40) {
                  return null;
               }
               $target = @readlink($next);
               if ($target === false) {
                  return null;
               }
               if (isSet($ancestors[$next]) === false) {
                  $ancestors[$next] = [true, $node[0], $node[1], $node[2], $node[7], $node[9], $node[10], $target];
               }
               if ($target[0] === '/') {
                  $baseCur = '/';
                  $target = ltrim($target, '/');
               }
               if ($target !== '') {
                  foreach (array_reverse(explode('/', $target)) as $part) {
                     $baseStack[] = $part;
                  }
               }
               continue;
            }

            if ($nodeType === 0040000) {
               $baseDirs[$next] = [false, $node[0], $node[1], $node[2], 0, 0, 0, ''];
               $baseCur = $next;
               continue;
            }

            return null;
         }

         if ($baseCur !== $root) {
            return null;
         }
      }
      if (isSet($ancestors[$root]) === false) {
         $ancestors[$root] = [false, $rootNode[0], $rootNode[1], $rootNode[2], 0, 0, 0, ''];
      }

      $cur = $root;
      $nameDirs = [];
      $stack = array_reverse(explode('/', $name));
      $nameHops = 0;
      $reachedFile = false;

      while ($stack !== []) {
         $segment = array_pop($stack);
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            if ($cur !== '/' && isSet($ancestors[$cur]) === false) {
               if (isSet($nameDirs[$cur]) === true) {
                  $ancestors[$cur] = $nameDirs[$cur];
               }
               else {
                  clearstatcache(false, $cur);
                  $upNode = @lstat($cur);
                  if ($upNode === false || ($upNode[2] & 0170000) !== 0040000) {
                     return null;
                  }
                  $ancestors[$cur] = [false, $upNode[0], $upNode[1], $upNode[2], 0, 0, 0, ''];
               }
            }
            $cur = dirname($cur);
            $reachedFile = false;
            continue;
         }

         $next = $cur === '/' ? "/{$segment}" : "{$cur}/{$segment}";
         clearstatcache(false, $next);
         $node = @lstat($next);
         if ($node === false) {
            return null;
         }

         $nodeType = $node[2] & 0170000;
         if ($nodeType === 0120000) {
            if (++$hops > 40) {
               return null;
            }
            $nameHops++;
            $target = @readlink($next);
            if ($target === false) {
               return null;
            }
            // ? Every intermediate symlink hop (and any symlink when baseDir !== root)
            //   is pinned in $ancestors; a sole 0-hop leaf symlink under a non-symlink
            //   base is already checked directly by verify() via $descriptor['isLink'].
            $isSoleLeaf = $stack === [] && $nameHops === 1 && $baseDir === $root;
            if ($isSoleLeaf === false && isSet($ancestors[$next]) === false) {
               $ancestors[$next] = [true, $node[0], $node[1], $node[2], $node[7], $node[9], $node[10], $target];
            }

            if ($target[0] === '/') {
               $cur = '/';
               $target = ltrim($target, '/');
            }
            if ($target !== '') {
               foreach (array_reverse(explode('/', $target)) as $part) {
                  $stack[] = $part;
               }
            }
            $reachedFile = false;
            continue;
         }

         if ($nodeType === 0040000) {
            $dirEntry = [false, $node[0], $node[1], $node[2], 0, 0, 0, ''];
            if (str_starts_with($next, "{$root}/") === true) {
               if (isSet($ancestors[$next]) === false) {
                  $ancestors[$next] = $dirEntry;
               }
            }
            else {
               $nameDirs[$next] = $dirEntry;
            }
            $cur = $next;
            $reachedFile = false;
            continue;
         }

         if ($nodeType === 0100000) {
            if ($stack !== []) {
               return null;
            }
            if ($node[0] !== $expectedStat['dev'] || $node[1] !== $expectedStat['ino']) {
               return null;
            }
            if ($nameHops > 0 && isSet($ancestors[$next]) === false) {
               $ancestors[$next] = [false, $node[0], $node[1], $node[2], 0, 0, 0, ''];
            }
            $cur = $next;
            $reachedFile = true;
            continue;
         }

         return null;
      }

      if (
         $reachedFile === false
         || $cur !== $expectedPath
         || str_starts_with($cur, "{$root}/") === false
      ) {
         return null;
      }

      return $ancestors;
   }

   /**
    * Check whether PHP's cached resolution of a name differs from the disk:
    * the path it gave no longer exists, or is another file than the one the
    * name leads to now.
    *
    * @param false|string $path The cached resolution (`realpath()`), or false.
    * @param array<int|string,int> $named The stat() of the name, taken from the disk.
    *
    * @return bool Whether the name must be resolved afresh.
    */
   private function differ (false|string $path, array $named): bool
   {
      // ? No resolution at all: nothing cached to drop
      if ($path === false) {
         return false;
      }

      $target = @stat($path);

      // :
      return $target === false
         || $target['dev'] !== $named['dev'] || $target['ino'] !== $named['ino'];
   }

   /**
    * Emit response headers and send the resolved static representation.
    */
   private function respond (
      Response $Response,
      string $type,
      string $cache,
      null|string $coding,
      bool $varied,
      string $contents
   ): Response
   {
      if ($varied === true) {
         $Response->Header->vary('Accept-Encoding');
      }

      $Response->Header->set('Content-Type', $type);
      $Response->Header->set('Cache-Control', $cache);

      if ($coding !== null) {
         $Response->Header->set('Content-Encoding', $coding);
      }

      return $Response->send($contents);
   }

   /**
    * Build the disk-identity descriptor (`lstat`, ancestor folders and intermediate symlink hops and, for symlinks, target `stat` and `readlink()`) of a path.
    *
    * @param null|array<int|string,int> $stat Resolved target stat when admitted/opened, or null to probe.
    * @param null|array<int|string,int> $lstat Leaf lstat captured during `admit()`, or null to probe `$probe`.
    * @param array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}> $ancestors Verified ancestor folders and intermediate symlink hops.
    *
    * @return array{
    *    present:bool,
    *    usable:bool,
    *    dev:int,
    *    ino:int,
    *    mode:int,
    *    size:int,
    *    mtime:int,
    *    ctime:int,
    *    isLink:bool,
    *    linkDev:int,
    *    linkIno:int,
    *    linkMode:int,
    *    linkSize:int,
    *    linkMtime:int,
    *    linkCtime:int,
    *    linkTarget:null|string,
    *    ancestors:array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>,
    *    checkedAt:int,
    *    body:null|string
    * }
    */
   private function record (
      null|array $stat,
      null|array $lstat,
      array $ancestors,
      bool $usable,
      int $checkedAt,
      null|string $probe = null,
      null|string $linkTarget = null
   ): array
   {
      if ($lstat === null && $probe !== null) {
         $raw = @lstat($probe);
         $lstat = $raw !== false ? $raw : null;
      }

      if ($lstat === null) {
         return [
            'present' => false,
            'usable' => false,
            'dev' => -1,
            'ino' => -1,
            'mode' => 0,
            'size' => 0,
            'mtime' => 0,
            'ctime' => 0,
            'isLink' => false,
            'linkDev' => 0,
            'linkIno' => 0,
            'linkMode' => 0,
            'linkSize' => 0,
            'linkMtime' => 0,
            'linkCtime' => 0,
            'linkTarget' => null,
            'ancestors' => [],
            'checkedAt' => $checkedAt,
            'body' => null,
         ];
      }

      $isRegular = ($lstat[2] & 0170000) === 0100000;
      if ($stat === null && $probe !== null) {
         $rawStat = $isRegular ? $lstat : @stat($probe);
         $stat = $rawStat !== false ? $rawStat : null;
      }

      if ($isRegular === true && $stat !== null && $lstat[0] === $stat['dev'] && $lstat[1] === $stat['ino']) {
         return [
            'present' => true,
            'usable' => $usable,
            'dev' => $stat['dev'],
            'ino' => $stat['ino'],
            'mode' => $stat['mode'],
            'size' => $stat['size'],
            'mtime' => $stat['mtime'],
            'ctime' => $stat['ctime'],
            'isLink' => false,
            'linkDev' => 0,
            'linkIno' => 0,
            'linkMode' => 0,
            'linkSize' => 0,
            'linkMtime' => 0,
            'linkCtime' => 0,
            'linkTarget' => null,
            'ancestors' => $ancestors,
            'checkedAt' => $checkedAt,
            'body' => null,
         ];
      }

      $hasTarget = $stat !== null;
      if ($linkTarget === null && $probe !== null && ($lstat[2] & 0170000) === 0120000) {
         $rawLink = @readlink($probe);
         if ($rawLink !== false) {
            $linkTarget = $rawLink;
            if ($ancestors === []) {
               if ($rawLink[0] === '/') {
                  $pCur = '/';
                  $pTarget = ltrim($rawLink, '/');
               }
               else {
                  $pDir = dirname($probe);
                  $pRealDir = realpath($pDir);
                  $pCur = $pRealDir !== false ? $pRealDir : $pDir;
                  $pTarget = $rawLink;
               }
               $pStack = $pTarget !== '' ? array_reverse(explode('/', $pTarget)) : [];
               $pHops = 0;
               while ($pStack !== []) {
                  $pSeg = array_pop($pStack);
                  if ($pSeg === '' || $pSeg === '.') {
                     continue;
                  }
                  if ($pSeg === '..') {
                     if ($pCur !== '/' && isSet($ancestors[$pCur]) === false) {
                        clearstatcache(false, $pCur);
                        $pUp = @lstat($pCur);
                        if ($pUp === false || ($pUp[2] & 0170000) !== 0040000) {
                           break;
                        }
                        $ancestors[$pCur] = [false, $pUp[0], $pUp[1], $pUp[2], 0, 0, 0, ''];
                     }
                     $pCur = dirname($pCur);
                     continue;
                  }
                  $pNext = $pCur === '/' ? "/{$pSeg}" : "{$pCur}/{$pSeg}";
                  clearstatcache(false, $pNext);
                  $pNode = @lstat($pNext);
                  if ($pNode === false) {
                     break;
                  }
                  $pType = $pNode[2] & 0170000;
                  if ($pType === 0120000) {
                     if (++$pHops > 40) {
                        break;
                     }
                     $pSub = @readlink($pNext);
                     if ($pSub === false) {
                        break;
                     }
                     if (isSet($ancestors[$pNext]) === false) {
                        $ancestors[$pNext] = [true, $pNode[0], $pNode[1], $pNode[2], $pNode[7], $pNode[9], $pNode[10], $pSub];
                     }
                     if ($pSub[0] === '/') {
                        $pCur = '/';
                        $pSub = ltrim($pSub, '/');
                     }
                     if ($pSub !== '') {
                        foreach (array_reverse(explode('/', $pSub)) as $pPart) {
                           $pStack[] = $pPart;
                        }
                     }
                     continue;
                  }
                  if ($pType === 0040000) {
                     if (isSet($ancestors[$pNext]) === false) {
                        $ancestors[$pNext] = [false, $pNode[0], $pNode[1], $pNode[2], 0, 0, 0, ''];
                     }
                     $pCur = $pNext;
                     continue;
                  }
                  if ($pType === 0100000 && $pStack === [] && isSet($ancestors[$pNext]) === false) {
                     $ancestors[$pNext] = [false, $pNode[0], $pNode[1], $pNode[2], 0, 0, 0, ''];
                  }
                  break;
               }
            }
         }
      }

      return [
         'present' => true,
         'usable' => $usable,
         'dev' => $hasTarget ? $stat['dev'] : -1,
         'ino' => $hasTarget ? $stat['ino'] : -1,
         'mode' => $hasTarget ? $stat['mode'] : 0,
         'size' => $hasTarget ? $stat['size'] : 0,
         'mtime' => $hasTarget ? $stat['mtime'] : 0,
         'ctime' => $hasTarget ? $stat['ctime'] : 0,
         'isLink' => true,
         'linkDev' => $lstat[0],
         'linkIno' => $lstat[1],
         'linkMode' => $lstat[2],
         'linkSize' => $lstat[7],
         'linkMtime' => $lstat[9],
         'linkCtime' => $lstat[10],
         'linkTarget' => $linkTarget,
         'ancestors' => $ancestors,
         'checkedAt' => $checkedAt,
         'body' => null,
      ];
   }

   /**
    * Verify that a cached file or sidecar descriptor, its ancestor folders and its intermediate symlink hops still match the live disk.
    *
    * @param array{
    *    present:bool,
    *    usable:bool,
    *    dev:int,
    *    ino:int,
    *    mode:int,
    *    size:int,
    *    mtime:int,
    *    ctime:int,
    *    isLink:bool,
    *    linkDev:int,
    *    linkIno:int,
    *    linkMode:int,
    *    linkSize:int,
    *    linkMtime:int,
    *    linkCtime:int,
    *    linkTarget:null|string,
    *    ancestors:array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>
    * } $descriptor
    * @param array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}> $verified Ancestor descriptors already verified on this request.
    */
   private function verify (string $full, array $descriptor, array $verified = []): bool
   {
      $lstat = @lstat($full);
      if ($descriptor['present'] === false) {
         return $lstat === false;
      }
      if ($lstat === false) {
         return false;
      }

      if ($descriptor['isLink'] === false) {
         if (
            $lstat[0] !== $descriptor['dev']
            || $lstat[1] !== $descriptor['ino']
            || $lstat[2] !== $descriptor['mode']
            || $lstat[7] !== $descriptor['size']
            || $lstat[9] !== $descriptor['mtime']
            || $lstat[10] !== $descriptor['ctime']
         ) {
            return false;
         }
      }
      else {
         if (
            $lstat[0] !== $descriptor['linkDev']
            || $lstat[1] !== $descriptor['linkIno']
            || $lstat[2] !== $descriptor['linkMode']
            || $lstat[7] !== $descriptor['linkSize']
            || $lstat[9] !== $descriptor['linkMtime']
            || $lstat[10] !== $descriptor['linkCtime']
            || ($descriptor['linkTarget'] !== null && @readlink($full) !== $descriptor['linkTarget'])
         ) {
            return false;
         }

         $stat = @stat($full);
         if ($stat === false) {
            if ($descriptor['dev'] !== -1) {
               return false;
            }
         }
         else if (
            $stat[0] !== $descriptor['dev']
            || $stat[1] !== $descriptor['ino']
            || $stat[2] !== $descriptor['mode']
            || $stat[7] !== $descriptor['size']
            || $stat[9] !== $descriptor['mtime']
            || $stat[10] !== $descriptor['ctime']
         ) {
            return false;
         }
      }

      if ($descriptor['ancestors'] !== []) {
         // ? No wakeup to share, checks already throttled, another wakeup or past the bound: verify every folder again
         $Event = isSet(TCP_Server_CLI::$Event) === true ? TCP_Server_CLI::$Event : null;
         $wake = $Event instanceof Poll || $Event instanceof Select ? $Event->wakeNS : 0;
         $now = (int) hrtime(true);
         if (
            $wake === 0
            || $this->revalidateNs > 0
            || $wake !== $this->ancestryWake
            || $now - $this->ancestryNS >= self::ANCESTRY_LIMIT_NS
         ) {
            $this->ancestry = [];
            $this->ancestryWake = $wake;
            $this->ancestryNS = $now;
         }

         foreach ($descriptor['ancestors'] as $dir => $expected) {
            if (isSet($verified[$dir]) === true && $verified[$dir] === $expected) {
               continue;
            }
            if (isSet($this->ancestry[$dir]) === true && $this->ancestry[$dir] === $expected) {
               continue;
            }
            $node = @lstat($dir);
            if (
               $node === false
               || $node[0] !== $expected[1]
               || $node[1] !== $expected[2]
               || $node[2] !== $expected[3]
               || (
                  $expected[0] === true
                  && (
                     $node[7] !== $expected[4]
                     || $node[9] !== $expected[5]
                     || $node[10] !== $expected[6]
                     || @readlink($dir) !== $expected[7]
                  )
               )
            ) {
               $this->ancestry = [];
               return false;
            }
            $this->ancestry[$dir] = $expected;
         }
      }

      return true;
   }

   /**
    * Insert or update an entry in the bounded LRU cache, evicting oldest entries when over budget.
    *
    * @param array{
    *    present:bool,
    *    usable:bool,
    *    dev:int,
    *    ino:int,
    *    mode:int,
    *    size:int,
    *    mtime:int,
    *    ctime:int,
    *    isLink:bool,
    *    linkDev:int,
    *    linkIno:int,
    *    linkMode:int,
    *    linkSize:int,
    *    linkMtime:int,
    *    linkCtime:int,
    *    linkTarget:null|string,
    *    ancestors:array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>,
    *    type:string,
    *    body:null|string,
    *    bytes:int,
    *    checkedAt:int,
    *    codings:array<string,array{
    *       present:bool,
    *       usable:bool,
    *       dev:int,
    *       ino:int,
    *       mode:int,
    *       size:int,
    *       mtime:int,
    *       ctime:int,
    *       isLink:bool,
    *       linkDev:int,
    *       linkIno:int,
    *       linkMode:int,
    *       linkSize:int,
    *       linkMtime:int,
    *       linkCtime:int,
    *       linkTarget:null|string,
    *       ancestors:array<string,array{0:bool,1:int,2:int,3:int,4:int,5:int,6:int,7:string}>,
    *       checkedAt:int,
    *       body:null|string
    *    }>
    * } $entry
    */
   private function store (string $file, array $entry, null|string $activeCoding): void
   {
      if (isSet($this->cache[$file]) === true) {
         $this->cachedBytes -= $this->cache[$file]['bytes'];
         unset($this->cache[$file]);
      }

      if ($this->maxMemory === 0 || $entry['present'] === false || $entry['usable'] === false) {
         return;
      }

      $bytes = $entry['body'] !== null ? max(1, strlen($entry['body'])) : 0;
      foreach ($entry['codings'] as $variant) {
         if ($variant['body'] !== null) {
            $bytes += max(1, strlen($variant['body']));
         }
      }

      // ? Multiple cached codings of one asset together exceed maxMemory: keep only the active representation
      if ($bytes > $this->maxMemory) {
         if ($activeCoding !== null) {
            $entry['body'] = null;
            foreach ($entry['codings'] as $candidate => $_) {
               if ($candidate !== $activeCoding) {
                  $entry['codings'][$candidate]['body'] = null;
               }
            }
            $activeBody = $entry['codings'][$activeCoding]['body'] ?? null;
            $bytes = $activeBody !== null ? max(1, strlen($activeBody)) : 0;
         }
         else {
            foreach ($entry['codings'] as $candidate => $_) {
               $entry['codings'][$candidate]['body'] = null;
            }
            $bytes = $entry['body'] !== null ? max(1, strlen($entry['body'])) : 0;
         }
      }

      if ($bytes === 0 || $bytes > $this->maxMemory) {
         return;
      }

      $maxEntries = max(16, intdiv($this->maxMemory, 128));
      while (
         $this->cache !== []
         && ($this->cachedBytes + $bytes > $this->maxMemory || count($this->cache) >= $maxEntries)
      ) {
         $oldest = array_key_first($this->cache);
         $this->cachedBytes -= $this->cache[$oldest]['bytes'];
         unset($this->cache[$oldest]);
      }

      $entry['bytes'] = $bytes;
      $this->cachedBytes += $bytes;
      $this->cache[$file] = $entry;
   }

   /**
    * Evict one entry from the cache and return its byte budget.
    */
   private function evict (string $file): void
   {
      if (isSet($this->cache[$file]) === false) {
         return;
      }

      $this->cachedBytes -= $this->cache[$file]['bytes'];
      unset($this->cache[$file]);
   }

   /**
    * Weigh the codings of `CODINGS` and `identity` by an `Accept-Encoding`
    * field value (RFC 9110 §12.5.3): `coding [ OWS ";" OWS "q=" qvalue ]`
    * elements, names case-insensitive, `x-gzip` as `gzip`, `*` for every
    * coding the field does not list. An element with another parameter or a
    * qvalue out of the RFC 9110 §12.4.2 grammar is ignored; `q=0` or no
    * listing refuses a coding. `identity` weighs 0 unless the field weighs
    * it, by name or through `*`.
    *
    * @param string $accept The Accept-Encoding field value ('' when absent).
    *
    * @return array{0:array<string,float>,1:float} Pre-sorted coding weights followed by identity weight.
    */
   private function weigh (string $accept): array
   {
      // ! Weight per listed coding; `*` stands for the others (null: not listed)
      $listed = [];
      $wildcard = null;

      // @@ Comma-separated elements — bounded to 64 entries, last listing wins
      $elements = explode(',', $accept, self::WEIGH_ELEMENTS_LIMIT + 1);
      if (count($elements) > self::WEIGH_ELEMENTS_LIMIT) {
         array_pop($elements);
      }

      foreach ($elements as $element) {
         $parameters = explode(';', $element, 3);
         $coding = strtolower(trim($parameters[0]));
         $weight = 1.0;

         // ? `coding ; q=qvalue` is the only parameter a coding takes, its
         //   qvalue 0 to 1 with at most 3 decimals (RFC 9110 §12.4.2)
         if (count($parameters) > 1) {
            $parameter = trim($parameters[1]);
            if (
               count($parameters) > 2
               || preg_match('/^[qQ]=(?:0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)$/', $parameter) !== 1
            ) {
               continue;
            }

            $weight = (float) substr($parameter, 2);
         }

         // ! RFC 9110 §8.4.1.3: `x-gzip` is `gzip`
         if ($coding === 'x-gzip') {
            $coding = 'gzip';
         }

         // @
         if ($coding === '*') {
            $wildcard = $weight;
         }
         else if ($coding === 'identity' || isSet(self::CODINGS[$coding]) === true) {
            $listed[$coding] = $weight;
         }
      }

      // :
      $weights = [];
      foreach (self::CODINGS as $coding => $_) {
         $weights[$coding] = $listed[$coding] ?? $wildcard ?? 0.0;
      }
      arsort($weights);

      $pair = [$weights, $listed['identity'] ?? $wildcard ?? 0.0];
      if ($this->maxMemory > 0 && strlen($accept) <= self::WEIGH_KEY_MAX_LENGTH) {
         if (count($this->weighed) >= self::WEIGH_CACHE_LIMIT) {
            $this->weighed = [];
         }
         $this->weighed[$accept] = $pair;
      }

      return $pair;
   }
}
