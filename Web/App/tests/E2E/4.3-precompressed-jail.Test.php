<?php


use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Web\App\Statics;


// ! The autoboot links `link-out.css.br` out of the jail, `link-php.css.br` to
//   a PHP source, `link-in.css.br` to `app.css.br` (in the jail) and
//   `link-stale.css.br` to the stale `stale.css.br` (the link itself is new),
//   makes the directory `dir.css.br` and the FIFO `fifo.css`, and dates the stale sidecars before
//   their original

// ! Case => [file, status, body file (null: none), Content-Encoding (null: none), Vary expected]
$cases = [
   // # A sidecar obeys the jail and symlink rules of the original
   ['link-out.css', 200, 'link-out.css', null, false],
   ['link-php.css', 200, 'link-php.css', null, false],
   ['dir.css', 200, 'dir.css', null, false],
   ['link-in.css', 200, 'app.css.br', 'br', true],
   // # A sidecar older than its original is never sent — a symlink judged
   //   by its target's mtime, not its own
   ['stale.css', 200, 'stale.css', null, false],
   ['link-stale.css', 200, 'link-stale.css', null, false],
   // # An empty sidecar is never a br or gzip stream
   ['empty.css', 200, 'empty.css', null, false],
   // # A sidecar never stands in for a missing original
   ['ghost.css', 404, null, null, false],
   // # A FIFO is readable but never a regular file: refused without blocking
   ['fifo.css', 404, null, null, false],
];

return new Test(
   description: 'A sidecar is used only when it is a fresh regular file the jail would serve as the original',

   requests: array_map(
      static fn (array $case): Closure => static fn (): string => "GET /p/{$case[0]} HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: br, gzip\r\n\r\n",
      $cases
   ),
   response: function (Request $Request, Response $Response, Router $Router) {
      yield $Router->route('/p/:file*', new Statics(path: 'precompressed', precompressed: true), [GET, HEAD]);
   },

   test: function (array $responses) use ($cases) {
      foreach ($cases as $position => [$file, $status, $source, $coding, $vary]) {
         $response = $responses[$position] ?? '';
         $label = '#' . ($position + 1) . " {$file}";

         [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];

         if (str_starts_with($head, "HTTP/1.1 {$status} ") === false) {
            return "{$label}: status is not {$status}: \n{$response}";
         }
         if ($source !== null && $body !== (string) file_get_contents(__DIR__ . "/fixtures/precompressed/{$source}")) {
            return "{$label}: body is not `{$source}`: \n{$response}";
         }
         if ($source === null && str_contains($body, 'app.css') === true) {
            return "{$label}: a sidecar answered for a missing original: \n{$response}";
         }
         if ($coding !== null && str_contains($head, "\r\nContent-Encoding: {$coding}") === false) {
            return "{$label}: Content-Encoding: {$coding} missing: \n{$head}";
         }
         if ($coding === null && stripos($head, "\r\nContent-Encoding:") !== false) {
            return "{$label}: no Content-Encoding expected: \n{$head}";
         }
         if ($vary !== (preg_match('/\r\nVary: [^\r]*Accept-Encoding/i', $head) === 1)) {
            return "{$label}: Vary: Accept-Encoding " . ($vary ? 'missing' : 'unexpected') . ": \n{$head}";
         }
         if ($status === 200 && str_contains($head, "\r\nContent-Type: text/css; charset=UTF-8") === false) {
            return "{$label}: the original media type is missing: \n{$head}";
         }
      }

      return true;
   }
);
