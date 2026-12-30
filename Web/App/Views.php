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


use function array_key_exists;

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * View conventions for the application shell.
 *
 * The core View resource already renders layouts (`@extends`), jails view
 * paths and shares/exports variables — this module only encodes the platform
 * conventions: a default layout at `views/layouts/main.template.php` and
 * variables shared with every render.
 */
class Views
{
   // * Config
   /** Default layout wrapping every rendered view. Empty disables it. */
   public string $layout = 'layouts/main';
   /** @var array<string,mixed> Variables shared with every render. */
   public array $shared = [];

   // * Metadata
   /** @var array<string,mixed> Keys and values owned by the last apply() call. */
   private array $applied = [];


   /**
    * Merge shared view variables.
    *
    * @param array<string,mixed> $variables
    */
   public function share (array $variables): self
   {
      // @
      foreach ($variables as $key => $value) {
         $this->shared[$key] = $value;
      }

      // :
      return $this;
   }

   /**
    * Apply the layout and shared variables onto the Response View resource.
    *
    * Keys removed from `$shared` since the last `apply()` are unset only when
    * `$Response->View->shared` still holds the value this instance wrote, so
    * keys registered directly through core `View::share()` remain untouched;
    * overriding a core-shared key through `Views::share()` transfers ownership.
    */
   public function apply (Response $Response): void
   {
      // @
      $Response->View->layout = $this->layout;

      foreach ($this->applied as $key => $previous) {
         if (
            array_key_exists($key, $this->shared) === false
            && array_key_exists($key, $Response->View->shared)
            && $Response->View->shared[$key] === $previous
         ) {
            unset($Response->View->shared[$key]);
         }
      }

      $applied = [];
      foreach ($this->shared as $key => $value) {
         $Response->View->shared[$key] = $value;
         $applied[$key] = $value;
      }
      $this->applied = $applied;
   }
}
