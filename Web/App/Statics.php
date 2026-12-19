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


use const Bootgly\WPI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * Invokable static-file handler: serves project assets inline with the
 * right media type — unlike `Response->upload()`, which is download
 * semantics (`Content-Disposition: attachment` + octet-stream, rejected
 * by browsers under `nosniff` for stylesheets/scripts).
 *
 * Register it on a catch-all param route:
 *
 *   yield $Router->route('/statics/:file*', new Statics, [GET, HEAD]);
 *
 * Files resolve inside the project `statics/` jail through `Files`
 * (percent-decoded once, path-normalized and base-contained); dotfiles
 * (but `.well-known/`), PHP sources — a symlink judged by its target — and
 * missing files answer 404; unknown extensions stay
 * `application/octet-stream`. Each file is read whole into memory.
 *
 * With `precompressed: true`, an asset's `<name>.br` / `<name>.gz` sidecar
 * is sent when the request's `Accept-Encoding` accepts it — only on a folder
 * your build alone writes, each sidecar replaced atomically (see `Files`):
 *
 *   yield $Router->route('/statics/:file*', new Statics(precompressed: true), [GET, HEAD]);
 */
class Statics
{
   // * Config
   /** Project directory (relative to the project root) that jails the assets. */
   public string $path {
      get => $this->Files->path;
   }
   /** Route param carrying the requested file (`:file*` by convention). */
   public private(set) string $param;
   /** Cache-Control header applied to every served asset. */
   public private(set) string $cache;
   /**
    * Whether the pre-compressed sidecar of an asset (`<name>.br`,
    * `<name>.gz`) the request accepts is sent in its place (see `Files`).
    */
   public bool $precompressed {
      get => $this->Files->precompressed;
   }
   /** Maximum per-worker memory budget in bytes for cached asset bodies (`0` disables caching). */
   public int $maxMemory {
      get => $this->Files->maxMemory;
   }
   /** Maximum byte size of a single asset representation eligible for memory caching. */
   public int $maxFileSize {
      get => $this->Files->maxFileSize;
   }
   /** Disk revalidation interval in seconds (`0.0` validates `lstat` on every request). */
   public float $revalidate {
      get => $this->Files->revalidate;
   }

   // * Metadata
   /** The jailed file server over `path`. */
   public private(set) Files $Files;


   /**
    * @param string $path Project directory (relative to the project root) that jails the assets.
    * @param string $param Route param carrying the requested file.
    * @param string $cache Cache-Control header applied to every served asset.
    * @param bool $precompressed Send the pre-compressed sidecar (`<name>.br`, `<name>.gz`) the request accepts.
    * @param int $maxMemory Per-worker cache memory budget in bytes (`0` disables memory caching).
    * @param int $maxFileSize Maximum byte size per cached asset representation (`0` disables memory caching).
    * @param float $revalidate Minimum interval in seconds between disk `lstat()` revalidations (`0.0` checks every hit).
    */
   public function __construct (
      string $path = 'statics',
      string $param = 'file',
      string $cache = 'public, max-age=3600',
      bool $precompressed = false,
      int $maxMemory = 16_777_216,
      int $maxFileSize = 524_288,
      float $revalidate = 0.0
   )
   {
      // * Config
      $this->param = $param;
      $this->cache = $cache;

      // * Metadata
      $this->Files = new Files($path, $precompressed, $maxMemory, $maxFileSize, $revalidate);
   }

   /**
    * Serve the routed asset inline, or answer 404.
    *
    * @param Request $Request
    * @param Response $Response
    */
   public function __invoke (object $Request, object $Response): object
   {
      // ! Routed file (catch-all param)
      $file = $this->Files->resolve((string) WPI->Router->Route->Params->{$this->param});

      // ? Refused: empty, null byte, absolute, the jail itself, dotfile
      if ($file === null) {
         return $Response(code: 404);
      }

      // @
      $Served = $this->Files->serve($file, $Response, $this->cache);

      // ?: Missing, unreadable or PHP source
      if ($Served === false) {
         return $Response(code: 404);
      }

      // :
      return $Served;
   }
}
