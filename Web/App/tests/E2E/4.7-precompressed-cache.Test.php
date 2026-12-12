<?php


use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Web\App\Statics;


$live = __DIR__ . '/fixtures/precompressed/cached-live.js';
$second = 1700000200;
$replace = static function (string $file, string $contents, int $mtime): void {
   file_put_contents("{$file}.next", $contents);
   touch("{$file}.next", $mtime);
   rename("{$file}.next", $file);
};
$brReq = "GET /pc/cached-live.js HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br;q=1, gzip;q=0.8\r\n\r\n";
$rawReq = "GET /pc/cached-live.js HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: identity\r\n\r\n";

return new Test(
   description: 'Statics in-memory cache serves repeated br/identity hits and flips on next request after same-length mv replacement',

   requests: [
      // # 1: seed raw + .br and fill cache (br)
      static function () use ($live, $second, $replace, $brReq): string {
         $replace($live, 'const v = "111";', $second);
         $replace("{$live}.br", 'BR-BODY-1', $second);

         return $brReq;
      },
      // # 2: warm br cache hit
      static fn (): string => $brReq,
      // # 3: identity hit (lazy raw fill)
      static fn (): string => $rawReq,
      // # 4: replace BOTH file and .br with exact same lengths in same second (static_staleness_probe pattern)
      static function () use ($live, $second, $replace, $brReq): string {
         $replace($live, 'const v = "222";', $second);
         $replace("{$live}.br", 'BR-BODY-2', $second);

         return $brReq;
      },
      // # 5: identity observes new raw bytes on next request
      static fn (): string => $rawReq,
   ],
   response: function (Request $Request, Response $Response, Router $Router) {
      yield $Router->route('/pc/:file*', new Statics(path: 'precompressed', precompressed: true), [GET, HEAD]);
   },

   test: function (array $responses) use ($live) {
      foreach ([$live, "{$live}.br", "{$live}.next", "{$live}.br.next"] as $file) {
         if (is_file($file) === true) {
            unlink($file);
         }
      }

      $expectations = [
         ['BR-BODY-1', true],
         ['BR-BODY-1', true],
         ['const v = "111";', false],
         ['BR-BODY-2', true],
         ['const v = "222";', false],
      ];

      foreach ($expectations as $index => [$expectedBody, $expectedBr]) {
         $raw = $responses[$index] ?? '';
         $n = $index + 1;
         [$head, $body] = explode("\r\n\r\n", $raw, 2) + [1 => ''];

         if (str_starts_with($head, 'HTTP/1.1 200 OK') === false) {
            return "Request #{$n}: expected 200 OK, got:\n{$raw}";
         }
         if ($body !== $expectedBody) {
            return "Request #{$n}: expected `{$expectedBody}`, got `{$body}`";
         }
         if ($expectedBr !== str_contains($head, "\r\nContent-Encoding: br")) {
            return "Request #{$n}: Content-Encoding mismatch:\n{$head}";
         }
         if (str_contains($head, "\r\nVary: Accept-Encoding") === false) {
            return "Request #{$n}: expected Vary: Accept-Encoding:\n{$head}";
         }
      }

      return true;
   }
);
