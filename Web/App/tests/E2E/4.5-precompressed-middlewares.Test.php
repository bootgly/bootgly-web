<?php


use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Compression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\ETag;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Web\App\Statics;


// ! The tags the core ETag middleware derives from each representation
$fixtures = __DIR__ . '/fixtures/precompressed';
$tag = static fn (string $file): string => 'W/"' . hash('xxh3', (string) file_get_contents("{$fixtures}/{$file}")) . '"';
$encoded = $tag('app.css.br');
$identity = $tag('app.css');

return new Test(
   description: 'A sidecar keeps its own ETag, is never compressed again and ignores Range',

   requests: [
      // # ETag: one tag per representation, each revalidates only itself
      static fn (): string => "GET /e/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n",
      static fn (): string => "GET /e/app.css HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "GET /e/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\nIf-None-Match: {$encoded}\r\n\r\n",
      static fn (): string => "GET /e/app.css HTTP/1.1\r\nHost: localhost\r\nIf-None-Match: {$encoded}\r\n\r\n",
      // # Compression: a sidecar is sent as it is, one coding only
      static fn (): string => "GET /c/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br, gzip\r\n\r\n",
      static fn (): string => "GET /c/only-gz.js HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: gzip\r\n\r\n",
      // # Range: the inline path answers the whole selected representation
      static fn (): string => "GET /p/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\nRange: bytes=0-3\r\n\r\n",
      // # Vary: merged into the one a handler set before, never twice
      static fn (): string => "GET /v/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n",
      static fn (): string => "GET /c/app.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: identity\r\n\r\n",
   ],
   response: function (Request $Request, Response $Response, Router $Router) {
      $Statics = new Statics(path: 'precompressed', precompressed: true);

      yield $Router->route('/e/:file*', $Statics, [GET, HEAD], middlewares: [new ETag]);
      yield $Router->route('/c/:file*', $Statics, [GET, HEAD], middlewares: [new Compression(minSize: 1)]);
      yield $Router->route('/p/:file*', $Statics, [GET, HEAD]);
      yield $Router->route('/v/:file*', static function (Request $Request, Response $Response) use ($Statics): object {
         $Response->Header->set('Vary', 'Origin');

         return $Statics($Request, $Response);
      }, [GET, HEAD]);
   },

   test: function (array $responses) use ($fixtures, $encoded, $identity) {
      $br = (string) file_get_contents("{$fixtures}/app.css.br");
      $raw = (string) file_get_contents("{$fixtures}/app.css");
      $gz = (string) file_get_contents("{$fixtures}/only-gz.js.gz");

      // ! Position => [status, present, absent, body (null: none)]
      $expectations = [
         [200, ["ETag: {$encoded}\r\n", "Content-Encoding: br\r\n"], [], $br],
         [200, ["ETag: {$identity}\r\n"], ['Content-Encoding:'], $raw],
         [304, ["ETag: {$encoded}\r\n"], [], null],
         [200, ["ETag: {$identity}\r\n"], ['Content-Encoding:'], $raw],
         [200, ["Content-Encoding: br\r\n"], ['Content-Encoding: gzip'], $br],
         [200, ["Content-Encoding: gzip\r\n"], [], $gz],
         [200, ["Content-Encoding: br\r\n", 'Content-Length: ' . strlen($br) . "\r\n"], ['Content-Range:', 'Accept-Ranges:'], $br],
         [200, ["Content-Encoding: br\r\n"], [], $br],
         [200, [], ['Content-Encoding:'], $raw],
      ];
      // ! Position => Vary tokens expected, each exactly once
      $varies = [
         7 => ['origin', 'accept-encoding'],
         8 => ['accept-encoding'],
      ];

      foreach ($expectations as $position => [$status, $present, $absent, $body]) {
         $response = $responses[$position] ?? '';
         $request = $position + 1;
         [$head, $rest] = explode("\r\n\r\n", $response, 2) + [1 => ''];
         $head .= "\r\n";

         if (str_starts_with($head, "HTTP/1.1 {$status} ") === false) {
            return "Request #{$request}: status is not {$status}: \n{$response}";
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
         if (substr_count(strtolower($head), "\r\ncontent-encoding:") > 1) {
            return "Request #{$request}: more than one Content-Encoding: \n{$head}";
         }
         if ($rest !== ($body ?? '')) {
            return "Request #{$request}: body mismatch (" . strlen($rest) . " bytes): \n{$response}";
         }
         if (isSet($varies[$position]) === true) {
            preg_match_all('/\r\nVary: ([^\r]*)/i', $head, $lines);
            $tokens = array_map('trim', explode(',', strtolower(implode(',', $lines[1]))));
            foreach ($varies[$position] as $token) {
               if (count(array_keys($tokens, $token, true)) !== 1) {
                  return "Request #{$request}: Vary must list `{$token}` exactly once: \n{$head}";
               }
            }
         }
      }

      return true;
   }
);
