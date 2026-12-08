<?php


use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Web\App\Statics;


// ! The request closures run in the client just before each request is sent:
//   each one changes the disk, the server must answer from the disk as it is
$live = __DIR__ . '/fixtures/precompressed/live.css';
$second = 1700000000;
// @ Replace a file the way a deploy does — a new inode under the old name
$replace = static function (string $file, string $contents, int $mtime): void {
   file_put_contents("{$file}.next", $contents);
   touch("{$file}.next", $mtime);
   rename("{$file}.next", $file);
};
$request = "GET /p/live.css HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br\r\n\r\n";

return new Test(
   description: 'Sidecars follow the disk: a replaced, refreshed, outdated or removed sidecar shows on the next request',

   requests: [
      // # 1: original and sidecar written together → the sidecar
      static function () use ($live, $second, $replace, $request): string {
         $replace($live, "/* live v1 */\n", $second);
         $replace("{$live}.br", 'brotli-v1', $second);

         return $request;
      },
      // # 2: the sidecar replaced (same length) → the new sidecar bytes
      static function () use ($live, $second, $replace, $request): string {
         $replace("{$live}.br", 'brotli-v2', $second);

         return $request;
      },
      // # 3: the original rewritten later → its sidecar is stale → the raw file
      static function () use ($live, $second, $replace, $request): string {
         $replace($live, "/* live v3 */\n", $second + 10);

         return $request;
      },
      // # 4: the sidecar regenerated as new as the original → the sidecar again
      static function () use ($live, $second, $request): string {
         touch("{$live}.br", $second + 10);

         return $request;
      },
      // # 5: the sidecar removed → the raw file, nothing varies
      static function () use ($live, $request): string {
         unlink("{$live}.br");

         return $request;
      },
      // # 6: the original rewritten again, then a sidecar older than it
      //   appears → the raw file
      static function () use ($live, $second, $replace, $request): string {
         $replace($live, "/* live v6 */\n", $second + 20);
         $replace("{$live}.br", 'brotli-v5', $second + 15);

         return $request;
      },
   ],
   response: function (Request $Request, Response $Response, Router $Router) {
      yield $Router->route('/p/:file*', new Statics(path: 'precompressed', precompressed: true), [GET, HEAD]);
   },

   test: function (array $responses) use ($live) {
      // ! The run's files go, passed or failed
      foreach ([$live, "{$live}.br", "{$live}.next", "{$live}.br.next"] as $file) {
         if (is_file($file) === true) {
            unlink($file);
         }
      }

      // ! Position => [body, encoded, Vary expected]
      $expectations = [
         ['brotli-v1', true, true],
         ['brotli-v2', true, true],
         ["/* live v3 */\n", false, false],
         ['brotli-v2', true, true],
         ["/* live v3 */\n", false, false],
         ["/* live v6 */\n", false, false],
      ];

      foreach ($expectations as $position => [$expected, $encoded, $vary]) {
         $response = $responses[$position] ?? '';
         $request = $position + 1;
         [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];

         if (str_starts_with($head, 'HTTP/1.1 200 OK') === false) {
            return "Request #{$request}: status is not 200: \n{$response}";
         }
         if ($body !== $expected) {
            return "Request #{$request}: expected `" . trim($expected) . "`, the disk was not followed: \n{$response}";
         }
         if ($encoded !== str_contains($head, "\r\nContent-Encoding: br")) {
            return "Request #{$request}: Content-Encoding: br " . ($encoded ? 'missing' : 'unexpected') . ": \n{$head}";
         }
         if ($vary !== (preg_match('/\r\nVary: [^\r]*Accept-Encoding/i', $head) === 1)) {
            return "Request #{$request}: Vary: Accept-Encoding " . ($vary ? 'missing' : 'unexpected') . ": \n{$head}";
         }
      }

      return true;
   }
);
