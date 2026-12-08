<?php

namespace Web\App;


use function assert;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Files, Statics and SPA serve pre-compressed sidecars only when asked, from the one coding map',
   test: function () {
      // @ Opt-in: off by default on every handler
      yield assert(
         assertion: new Files('statics')->precompressed === false
            && new Statics()->precompressed === false
            && new SPA()->precompressed === false,
         description: 'precompressed defaults to false'
      );

      // @ The handlers read the option of their one `Files` — no duplicate state
      $Statics = new Statics(path: 'public-assets', precompressed: true);
      $SPA = new SPA(path: 'spa-build', precompressed: true);
      yield assert(
         assertion: new Files('statics', precompressed: true)->precompressed === true
            && $Statics->precompressed === true && $Statics->Files->precompressed === true
            && $SPA->precompressed === true && $SPA->Files->precompressed === true
            && new ReflectionProperty(Statics::class, 'precompressed')->isVirtual() === true
            && new ReflectionProperty(SPA::class, 'precompressed')->isVirtual() === true,
         description: 'Statics->precompressed and SPA->precompressed are virtual hooks over the option of their Files'
      );

      // @ Coding → sidecar suffix, in server preference order (a tie goes to the first)
      yield assert(
         assertion: Files::CODINGS === ['br' => '.br', 'gzip' => '.gz'],
         description: 'br is preferred over gzip; their sidecars are `<name>.br` and `<name>.gz`'
      );
   }
);
