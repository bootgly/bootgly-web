<?php


use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Web\App\Statics;


$fixtures = __DIR__ . '/fixtures/precompressed';

return new Test(
   description: 'A sidecar answers with the original media type, its own encoding and length, Vary, and HEAD stays bodiless',

   requests: [
      // # GET and HEAD of the br representation
      static fn (): string => "GET /p/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n",
      static fn (): string => "HEAD /p/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n",
      // # GET and HEAD of the raw file that has sidecars
      static fn (): string => "GET /p/app.css HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "HEAD /p/app.css HTTP/1.1\r\nHost: localhost\r\n\r\n",
      // # The default handler (precompressed: false) never sends a sidecar
      static fn (): string => "GET /d/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br, gzip\r\n\r\n",
      // # The gzip sidecar of a script keeps the script's media type
      static fn (): string => "GET /p/only-gz.js HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: gzip\r\n\r\n",
   ],
   response: function (Request $Request, Response $Response, Router $Router) {
      yield $Router->route('/p/:file*', new Statics(path: 'precompressed', precompressed: true), [GET, HEAD]);
      yield $Router->route('/d/:file*', new Statics(path: 'precompressed'), [GET, HEAD]);
   },

   test: function (array $responses) use ($fixtures) {
      $css = "Content-Type: text/css; charset=UTF-8\r\n";
      $cache = "Cache-Control: public, max-age=3600\r\n";
      $vary = 'Vary: Accept-Encoding';
      $br = (string) file_get_contents("{$fixtures}/app.css.br");
      $raw = (string) file_get_contents("{$fixtures}/app.css");
      $gz = (string) file_get_contents("{$fixtures}/only-gz.js.gz");

      // ! Position => [present, absent, body (null: none — HEAD)]
      $expectations = [
         [[$css, $cache, $vary, "Content-Encoding: br\r\n", 'Content-Length: ' . strlen($br) . "\r\n"], [], $br],
         [[$css, $cache, $vary, "Content-Encoding: br\r\n", 'Content-Length: ' . strlen($br) . "\r\n"], [], null],
         [[$css, $cache, $vary, 'Content-Length: ' . strlen($raw) . "\r\n"], ['Content-Encoding:'], $raw],
         [[$css, $cache, $vary, 'Content-Length: ' . strlen($raw) . "\r\n"], ['Content-Encoding:'], null],
         [[$css, $cache, 'Content-Length: ' . strlen($raw) . "\r\n"], ['Content-Encoding:', 'Vary:'], $raw],
         [["Content-Type: text/javascript; charset=UTF-8\r\n", "Content-Encoding: gzip\r\n", $vary], [], $gz],
      ];

      foreach ($expectations as $position => [$present, $absent, $body]) {
         $response = $responses[$position] ?? '';
         $request = $position + 1;
         [$head, $rest] = explode("\r\n\r\n", $response, 2) + [1 => ''];
         $head .= "\r\n";

         if (str_starts_with($head, 'HTTP/1.1 200 OK') === false) {
            return "Request #{$request}: status is not 200: \n{$response}";
         }
         foreach ($present as $needle) {
            if (str_contains($head, $needle) === false) {
               return "Request #{$request}: `" . trim($needle) . "` missing: \n{$head}";
            }
         }
         foreach ($absent as $needle) {
            if (stripos($head, "\r\n{$needle}") !== false) {
               return "Request #{$request}: `{$needle}` must not be sent: \n{$head}";
            }
         }
         if ($rest !== ($body ?? '')) {
            return "Request #{$request}: body mismatch (" . strlen($rest) . ' bytes): ' . ($body === null ? 'HEAD must carry none' : 'not the expected representation');
         }
      }

      return true;
   }
);
