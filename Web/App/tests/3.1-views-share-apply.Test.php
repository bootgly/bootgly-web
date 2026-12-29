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


use function assert;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\View;


return new Test(
   description: 'It should share worker-persistent view variables and apply conventions onto the View resource',
   test: function () {
      // ! Views
      $Views = new Views;

      // @ Platform default
      yield assert(
         assertion: $Views->layout === 'layouts/main',
         description: 'The default layout convention is views/layouts/main'
      );

      // @ share() merges (later wins)
      $Views
         ->share(['app' => 'Blog', 'year' => 2026])
         ->share(['year' => 2027]);

      yield assert(
         assertion: $Views->shared === ['app' => 'Blog', 'year' => 2027],
         description: 'share() merges shared variables with later values winning'
      );

      // @ apply() pushes layout + worker-persistent shared variables onto the View resource
      $Response = new Response;
      $Views->layout = 'layouts/site';
      $Views->apply($Response);

      $UsesProp = new ReflectionProperty(View::class, 'uses');

      yield assert(
         assertion: $Response->View->layout === 'layouts/site'
            && $Response->View->shared === ['app' => 'Blog', 'year' => 2027]
            && $UsesProp->getValue($Response->View) === [],
         description: 'apply() sets View::$layout and View::$shared (via share(), not request-scoped export())'
      );

      // @ Surviving clean(), Resources::reset(), and clone/fork
      $Response->View->clean();
      $Response->Resources->reset();
      $Fork = clone $Response;

      yield assert(
         assertion: $Response->View->layout === 'layouts/site'
            && $Response->View->shared === ['app' => 'Blog', 'year' => 2027]
            && $Fork->View->layout === 'layouts/site'
            && $Fork->View->shared === ['app' => 'Blog', 'year' => 2027],
         description: 'Applied layout and shared variables survive View::clean(), Resources::reset(), and Response::defer() forks'
      );
   }
);
