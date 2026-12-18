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


use const BOOTGLY_STORAGE_DIR;
use function assert;
use function bin2hex;
use function dirname;
use function file_get_contents;
use function ini_get;
use function ini_set;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function rtrim;
use function str_contains;
use function symlink;
use function unlink;
use ReflectionMethod;
use ReflectionProperty;

use Bootgly\ABI\Context;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Logs\Handlers\File;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Mail\Message;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Demo\Auth\Mails;
use Web\App;


require_once dirname(__DIR__, 3) . '/projects/Demo/Auth/Mails.php';


/**
 * `Web\App::start()` registers its global `File` log sink through
 * `Context::locate('logs/{channel}.log')`, isolating mounted projects under
 * `projects/<Name>/storage/logs/{channel}.log` (falling back to
 * `storage/projects/<slug>/logs/{channel}.log` for bare `Context::bind($slug)`)
 * and keeping the kit root path when unmounted.
 * Also verifies `Demo\Auth\Mails::sink()` fails closed when `Context::prepare()` refuses.
 */
return new Test(
   description: 'It should isolate the global File log sink path via Context::locate() and refuse unsafe mail sink dirs',
   test: function () {
      $previousSinks = Logger::$Sinks;
      $previousErrorLog = (string) ini_get('error_log');
      $project = 'Alpha~WebApp_' . bin2hex(random_bytes(4));
      $HandlerProp = new ReflectionProperty(App::class, 'handler');
      $tempRoot = Temporaries::reserve('webapp-log-sink-root');
      $refusedBase = Temporaries::reserve('webapp-mail-sink-refused');
      $targetDir = "{$refusedBase}/target";
      $symlinkParent = "{$refusedBase}/link";
      $errorLogFile = "{$refusedBase}/error.log";

      $runStart = static function () use ($HandlerProp): string {
         Logger::$Sinks = new Handlers;
         $App = new App(Mode: Modes::Test);
         $App->Server = new class(Mode: Modes::Test) extends HTTP_Server_CLI {
            public function start (): bool
            {
               // @ No-op: inspect sinks registered before Server->start() without binding a socket
               return true;
            }
         };
         $HandlerProp->setValue($App, static function (): iterable {
            yield;
         });
         $App->start();

         $Registered = Logger::$Sinks->Handlers;
         $Sink = $Registered[0] ?? null;

         return $Sink instanceof File ? $Sink->path : '';
      };

      try {
         // # Bare Context::bind($slug): falls back to storage/projects/<slug>/logs/{channel}.log
         Context::bind($project);
         $expectedMounted = Context::locate('logs/{channel}.log');
         $mountedPath = $runStart();

         // # Mounted project with explicit Context::$root: overrides BOOTGLY_STORAGE_DIR
         Context::bind($project, $tempRoot);
         $expectedRooted = rtrim($tempRoot, '/') . '/logs/{channel}.log';
         $rootedPath = $runStart();

         // # Unmounted process: falls back to kit storage/logs/{channel}.log
         Context::reset();
         $expectedUnmounted = BOOTGLY_STORAGE_DIR . 'logs/{channel}.log';
         $unmountedPath = $runStart();

         yield assert(
            assertion: $mountedPath !== ''
               && $mountedPath === $expectedMounted
               && $mountedPath !== $unmountedPath
               && $rootedPath === $expectedRooted
               && $rootedPath !== $unmountedPath
               && $rootedPath !== $mountedPath
               && $unmountedPath === $expectedUnmounted,
            description: "App::start() isolates bare mounted ({$mountedPath}) and rooted ({$rootedPath}) log sinks from unmounted kit sink ({$unmountedPath})"
         );

         // # Demo\Auth\Mails::sink() refuses creation when Context::prepare() rejects a symlinked ancestor
         mkdir($targetDir, 0700, true);
         symlink($targetDir, $symlinkParent);
         $refusedRoot = "{$symlinkParent}/storage";
         $expectedRefusedDir = "{$refusedRoot}/mails/";
         Context::bind($project, $refusedRoot);

         $Message = new Message();
         $Message->from = 'no-reply@auth.localhost';
         $Message->to = 'user@example.test';
         $Message->subject = 'Refused';
         $Message->text = 'Must not be written.';

         ini_set('error_log', $errorLogFile);
         $SinkMethod = new ReflectionMethod(Mails::class, 'sink');
         $SinkMethod->invoke(null, $Message);
         ini_set('error_log', $previousErrorLog);

         $logged = (string) @file_get_contents($errorLogFile);

         yield assert(
            assertion: is_dir("{$targetDir}/storage") === false
               && is_dir("{$targetDir}/storage/mails") === false
               && str_contains($logged, "[Auth demo] mail sink directory refused: {$expectedRefusedDir}"),
            description: "Demo\\Auth\\Mails::sink() logs refusal and creates nothing when Context::prepare() returns false ({$logged})"
         );
      }
      finally {
         ini_set('error_log', $previousErrorLog);
         Logger::$Sinks = $previousSinks;
         Context::reset();
         @unlink($symlinkParent);
         @unlink($errorLogFile);
         @rmdir($targetDir);
         @rmdir($refusedBase);
         @rmdir($tempRoot);
      }
   }
);
