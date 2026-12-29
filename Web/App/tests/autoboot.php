<?php

namespace Web\App;

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      '1.1-controller-helpers',
      '2.1-controllers-map-expansion',
      '2.2-controllers-map-only-except',
      '3.1-views-share-apply',
      '4.1-app-configure-stack',
      '4.2-app-configure-configs',
      '4.3-app-log-sink-isolation',
      '4.4-app-default-layout-live',
      '5.1-files-resolve-types',
      '5.2-files-precompressed-config',
      '5.3-files-precompressed-statcache',
      '5.4-files-swapped-names',
      '5.5-files-switched-releases',
      '5.6-files-cache',
      '5.7-files-pass_ancestors',
   ]
);
