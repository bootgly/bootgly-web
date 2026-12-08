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
use function arsort;
use function clearstatcache;
use function count;
use function dirname;
use function explode;
use function fclose;
use function fopen;
use function fstat;
use function in_array;
use function lstat;
use function pathinfo;
use function preg_match;
use function rawurldecode;
use function realpath;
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
 * ! Memory: `serve()` reads the whole file into memory per request — right
 *   for stylesheets, scripts, images and fonts; stream video and large
 *   downloads with `Response->upload()` instead.
 *
 * ! Live disk: every `serve()` reads the regular file it judged through
 *   one handle opened on the resolved path, and checks that the name, as
 *   the disk resolves it now, leads to that file. PHP caches `realpath()`
 *   per process: a name whose file, target, folder or jail was replaced
 *   since it was cached is resolved afresh before it is judged. The jail
 *   lives in the project's folder as resolved when the project boots: a
 *   `current` release symlink above the project root is not followed by a
 *   request.
 *
 * ! Trust: the jail judges the disk as each request finds it. It does not
 *   defend against someone who can write to the folder while the worker
 *   reads it: renaming a folder on the path in that instant can still lead
 *   the read out of the jail (PHP has no `openat()`). Keep the folder
 *   writable only by your build or deploy.
 *
 * ! Pre-compressed sidecars (`precompressed: true`): `<name>.br` and
 *   `<name>.gz` next to a file are sent in its place when the request's
 *   `Accept-Encoding` accepts their coding — read from disk on every request,
 *   never compressed or written here. A sidecar is sent as the file itself,
 *   with its media type: enable it only on a folder your build alone writes,
 *   and replace a sidecar atomically (write a temporary name, then rename
 *   it) — one still being written can be sent truncated.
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


   /**
    * @param string $path Project directory (relative to the project root) that jails the files.
    * @param bool $precompressed Send the pre-compressed sidecar (`<name>.br`, `<name>.gz`) the request accepts.
    */
   public function __construct (string $path = 'statics', bool $precompressed = false)
   {
      // * Config
      $this->path = $path;
      $this->precompressed = $precompressed;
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
      // ! Fresh stats — PHP keeps the last stat()/lstat() of the process;
      //   its realpath cache stays (see admit())
      clearstatcache();

      // ! The file — jailed, a readable regular file, never a PHP source, open
      $admitted = $this->admit($file);

      // ? Missing, not a regular file, outside the jail, unreadable or a PHP source
      if ($admitted === null) {
         return false;
      }
      [$Handler, $stat, $extension] = $admitted;

      // ! The representation sent: the file itself unless a sidecar is chosen
      $Sidecar = null;
      $size = 0;
      $coding = null;
      $varied = false;
      $contents = false;

      try {
         // @ Pre-compressed sidecar the request accepts
         if ($this->precompressed === true) {
            // ! Codings by client weight — a tie keeps the order of CODINGS
            //   (stable sort); refused ones last, checked only for the Vary
            $weights = $this->weigh((string) $Response->Request?->Header->get('Accept-Encoding'));
            $identity = $weights['identity'];
            unset($weights['identity']);
            arsort($weights);

            // @@ The first usable sidecar of an accepted coding is sent; any
            //    usable sidecar makes the representation vary
            foreach ($weights as $candidate => $weight) {
               // ? Missing, not a regular file, outside the jail, unreadable or a PHP source
               $suffix = self::CODINGS[$candidate];
               $sidecar = $this->admit("{$file}{$suffix}");
               if ($sidecar === null) {
                  continue;
               }

               // ? Empty — never a br or gzip stream — or older than the file:
               //   stale, never sent
               if ($sidecar[1]['size'] === 0 || $sidecar[1]['mtime'] < $stat['mtime']) {
                  fclose($sidecar[0]);

                  continue;
               }

               $varied = true;

               // ? Refused, or weighed below the file itself
               if ($weight <= 0.0 || $weight < $identity) {
                  fclose($sidecar[0]);

                  continue;
               }

               // @ An accepted coding — this sidecar is the representation
               $Sidecar = $sidecar[0];
               $size = $sidecar[1]['size'];
               $coding = $candidate;

               break;
            }
         }

         // @ The body — a sidecar that cannot be read whole (a read error, or
         //   a size other than the one it had when opened) falls back to the file
         if ($Sidecar !== null) {
            $contents = @stream_get_contents($Sidecar);
            if ($contents === false || strlen($contents) !== $size) {
               $coding = null;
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

      // @ The answer depends on Accept-Encoding whenever a sidecar exists
      if ($varied === true) {
         $Response->Header->vary('Accept-Encoding');
      }

      // @ Media type of the file — a sidecar keeps it; unknown types stay
      //   generic (nosniff-safe)
      $Response->Header->set('Content-Type', self::TYPES[$extension] ?? 'application/octet-stream');
      $Response->Header->set('Cache-Control', $cache);

      // @ A sidecar body is encoded already: say with which coding (the
      //   Compression middleware leaves a coded body alone)
      if ($coding !== null) {
         $Response->Header->set('Content-Encoding', $coding);
      }

      // :
      return $Response->send($contents);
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
    * @return null|array{resource,array<int|string,int>,string} The open handle (the caller closes it), its fstat() and the lowercase extension of the real target, or null when it is refused.
    */
   private function admit (string $name, bool $fresh = false): null|array
   {
      // ! The file the name leads to now — by the disk, never by PHP's
      //   realpath cache
      $base = $this->base;
      $named = @stat("{$base}{$name}");

      // ? Missing
      if ($named === false) {
         return null;
      }

      // ! Jail — contained in the base, the exact file only
      $File = new File("{$base}{$name}", base: $base);
      $File->convert = false;

      // ? Not a regular file, outside the jail or unreadable — judged afresh
      //   when the cached resolution that refused it leads elsewhere than the
      //   name (a symlink out of the jail, now a file of it)
      if ($File->readable === false) {
         if ($fresh === false && $this->differ(realpath("{$base}{$name}"), $named) === true) {
            clearstatcache(true);

            return $this->admit($name, fresh: true);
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

      // ! Still the regular file the name leads to: the name, as the disk
      //   resolved it above, leads to the opened file; so does the resolved
      //   path; and every folder between the jail and it is still a folder —
      //   never a symlink put in its place
      $link = @lstat($path);
      $moved = $link === false
         || ($stat['mode'] & 0170000) !== 0100000
         || $named['dev'] !== $stat['dev'] || $named['ino'] !== $stat['ino']
         || $link['dev'] !== $stat['dev'] || $link['ino'] !== $stat['ino'];
      $folder = dirname($path);
      // @@ Folders below the jail, deepest first
      while ($moved === false && strlen($folder) > strlen($root)) {
         $node = @lstat($folder);
         $moved = $node === false || ($node['mode'] & 0170000) !== 0040000;
         $folder = dirname($folder);
      }

      // ? Replaced since PHP cached its resolution (the name, its target, a
      //   folder on it or the jail itself): judged again by the disk as it
      //   is now; replaced while being judged: refused
      if ($moved === true) {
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
      return [$Handler, $stat, $extension];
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
    * @return array<string,float> The weight of each coding of `CODINGS`, in its order, then of `identity`.
    */
   private function weigh (string $accept): array
   {
      // ! Weight per listed coding; `*` stands for the others (null: not listed)
      $listed = [];
      $wildcard = null;

      // @@ Comma-separated elements — the last listing of a coding wins
      foreach (explode(',', $accept) as $element) {
         $parameters = explode(';', $element);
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
      $weights['identity'] = $listed['identity'] ?? $wildcard ?? 0.0;

      return $weights;
   }
}
