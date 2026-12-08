<?php


use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Web\App\Statics;


// ! Case => [file, Accept-Encoding (null: no field), sidecar served (null: the raw file), Vary expected]
$cases = [
   // # Weights decide; a tie goes to br
   ['app.css', 'br;q=1, gzip;q=0.8', 'br', true],
   ['app.css', 'gzip, br', 'br', true],
   ['app.css', 'gzip;q=1, br;q=0.5', 'gzip', true],
   ['app.css', 'gzip ; q=0.8, br ; q=0.5', 'gzip', true],
   ['app.css', 'gzip;Q=0.5, br;q=0.4', 'gzip', true],
   // # A qvalue out of the RFC 9110 §12.4.2 grammar drops its element
   ['app.css', 'gzip;q=1.5, br;q=0.5', 'br', true],
   ['app.css', 'br;q=.5, gzip;q=0.4', 'gzip', true],
   ['app.css', 'br;q= 0.5, gzip;q=0.4', 'gzip', true],
   ['app.css', 'br;q=0.0001', null, true],
   ['app.css', 'br;q=-1, gzip;q=0', null, true],
   ['app.css', 'br;q=1.000, gzip;q=1.', 'br', true],
   ['app.css', 'gzip;q=1., br;q=0.5', 'gzip', true],
   ['app.css', 'br;q=0., *', 'gzip', true],
   ['app.css', 'br;q=0.001', 'br', true],
   // # The last listing of a coding, or of `*`, wins
   ['app.css', 'br;q=0, br', 'br', true],
   ['app.css', '*, *;q=0', null, true],
   // # A coding takes no parameter but its weight: a malformed element is ignored
   ['app.css', 'br;x=9, gzip;q=0.5', 'gzip', true],
   ['app.css', 'br;q=1;x=y, gzip;q=0.5', 'gzip', true],
   // # q=0 excludes a coding
   ['app.css', 'br;q=0, gzip', 'gzip', true],
   ['app.css', 'br;q=0, gzip;q=0', null, true],
   // # Coding names are case-insensitive; x-gzip is gzip (RFC 9110 §8.4.1.3)
   ['app.css', 'BR', 'br', true],
   ['app.css', 'x-gzip', 'gzip', true],
   // # `*` covers every coding the field does not list
   ['app.css', '*', 'br', true],
   ['app.css', '*;q=0.5, br;q=0', 'gzip', true],
   ['app.css', 'gzip;q=0.5, *;q=0.9', 'br', true],
   // # A coding weighed below identity (named or through `*`) loses to the raw file
   ['app.css', 'identity;q=1, br;q=0.001', null, true],
   ['app.css', 'identity;q=0.5, br', 'br', true],
   ['app.css', 'br;q=0.5, identity;q=0.5', 'br', true],
   ['app.css', '*;q=0.5, br;q=0.4', 'gzip', true],
   ['app.css', '*;q=0.5, br;q=0.4, gzip;q=0.3', null, true],
   // # identity, no field, codings without a sidecar → the raw file
   ['app.css', 'identity', null, true],
   ['app.css', null, null, true],
   ['app.css', 'deflate, zstd', null, true],
   // # A missing sidecar falls through to the next acceptable one
   ['only-gz.js', 'br, gzip', 'gzip', true],
   ['only-gz.js', 'br', null, true],
   // # No sidecar at all: raw, and nothing varies
   ['plain.txt', 'br, gzip', null, false],
];

return new Test(
   description: 'Statics(precompressed: true) picks the sidecar by Accept-Encoding weights, br on a tie',

   requests: array_map(
      static fn (array $case): Closure => static fn (): string => "GET /p/{$case[0]} HTTP/1.1\r\nHost: localhost\r\n"
         . ($case[1] === null ? '' : "Accept-Encoding: {$case[1]}\r\n") . "\r\n",
      $cases
   ),
   response: function (Request $Request, Response $Response, Router $Router) {
      yield $Router->route('/p/:file*', new Statics(path: 'precompressed', precompressed: true), [GET, HEAD]);
   },

   test: function (array $responses) use ($cases) {
      $suffixes = ['br' => '.br', 'gzip' => '.gz'];

      foreach ($cases as $position => [$file, $accept, $coding, $vary]) {
         $response = $responses[$position] ?? '';
         $label = "#" . ($position + 1) . " {$file} / " . ($accept ?? '(no Accept-Encoding)');

         [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];
         $expected = (string) file_get_contents(__DIR__ . "/fixtures/precompressed/{$file}" . ($coding === null ? '' : $suffixes[$coding]));

         if (str_starts_with($head, 'HTTP/1.1 200 OK') === false) {
            return "{$label}: status is not 200: \n{$response}";
         }
         if ($body !== $expected) {
            return "{$label}: body is not the " . ($coding ?? 'raw') . " representation: \n{$response}";
         }
         if ($coding !== null && str_contains($head, "\r\nContent-Encoding: {$coding}") === false) {
            return "{$label}: Content-Encoding: {$coding} missing: \n{$head}";
         }
         if ($coding === null && stripos($head, "\r\nContent-Encoding:") !== false) {
            return "{$label}: the raw file must carry no Content-Encoding: \n{$head}";
         }
         if ($vary !== (preg_match('/\r\nVary: [^\r]*Accept-Encoding/i', $head) === 1)) {
            return "{$label}: Vary: Accept-Encoding " . ($vary ? 'missing' : 'unexpected') . ": \n{$head}";
         }
      }

      return true;
   }
);
