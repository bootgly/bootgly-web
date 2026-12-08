<?php


use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Web\App\SPA;


$fixtures = __DIR__ . '/fixtures/precompressed';

return new Test(
   description: 'SPA(precompressed: true) sends the sidecars of its files and of the index fallback',

   requests: [
      // # A file of the build
      static fn (): string => "GET /app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: gzip, br\r\n\r\n",
      // # A client-side route and the root → the index, through its sidecar
      static fn (): string => "GET /creative/library HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n",
      static fn (): string => "GET / HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: gzip\r\n\r\n",
      // # Without Accept-Encoding the raw index, still varying
      static fn (): string => "GET /creative/library HTTP/1.1\r\nHost: localhost\r\n\r\n",
   ],
   response: function (Request $Request, Response $Response, Router $Router) {
      $SPA = new SPA(path: 'precompressed', precompressed: true);

      yield $Router->route('/', $SPA, [GET, HEAD]);
      yield $Router->route('/:file*', $SPA, [GET, HEAD]);
   },

   test: function (array $responses) use ($fixtures) {
      $html = "Content-Type: text/html; charset=UTF-8\r\n";
      $revalidate = "Cache-Control: no-cache\r\n";

      // ! Position => [present, body file, encoded]
      $expectations = [
         [["Content-Type: text/css; charset=UTF-8\r\n", "Content-Encoding: br\r\n"], 'app.css.br', true],
         [[$html, $revalidate, "Content-Encoding: br\r\n"], 'index.html.br', true],
         [[$html, $revalidate, "Content-Encoding: gzip\r\n"], 'index.html.gz', true],
         [[$html, $revalidate], 'index.html', false],
      ];

      foreach ($expectations as $position => [$present, $source, $encoded]) {
         $response = $responses[$position] ?? '';
         $request = $position + 1;
         [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];
         $head .= "\r\n";

         if (str_starts_with($head, 'HTTP/1.1 200 OK') === false) {
            return "Request #{$request}: status is not 200: \n{$response}";
         }
         foreach ($present as $needle) {
            if (str_contains($head, $needle) === false) {
               return "Request #{$request}: `" . trim($needle) . "` missing: \n{$head}";
            }
         }
         if ($encoded === false && stripos($head, "\r\nContent-Encoding:") !== false) {
            return "Request #{$request}: the raw index must carry no Content-Encoding: \n{$head}";
         }
         if (preg_match('/\r\nVary: [^\r]*Accept-Encoding/i', $head) !== 1) {
            return "Request #{$request}: Vary: Accept-Encoding missing: \n{$head}";
         }
         if ($body !== (string) file_get_contents("{$fixtures}/{$source}")) {
            return "Request #{$request}: body is not `{$source}`: \n{$response}";
         }
      }

      return true;
   }
);
