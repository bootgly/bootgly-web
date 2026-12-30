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

      // @ COR-L6 + L2-L4 + R3-L2-F1: Removing/clearing $Views->shared removes owned keys on apply()
      //   WITHOUT discarding variables registered directly via core View::share() (even if a previously
      //   dropped key was subsequently re-shared directly through core View::share())
      $Response->View->share(['site' => 'boot']);
      $Views->shared = ['app' => 'Blog'];
      $Views->apply($Response);
      $afterRemove = $Response->View->shared;

      $Views->shared = [];
      $Response->View->share(['app' => 'core']);
      $Views->apply($Response);
      $afterCoreReclaim = $Response->View->shared;

      $Views->shared = ['temp' => 1];
      $Views->apply($Response);
      $Views->shared = [];
      $Views->apply($Response);
      $afterClear = $Response->View->shared;

      yield assert(
         assertion: $afterRemove === ['app' => 'Blog', 'site' => 'boot']
            && $afterCoreReclaim === ['app' => 'core', 'site' => 'boot']
            && $afterClear === ['app' => 'core', 'site' => 'boot'],
         description: 'COR-L6 + L2-L4: apply() removes dropped/cleared Views keys while preserving core View::share() keys (including reclaimed keys)'
      );
   }
);
