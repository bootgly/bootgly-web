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


use function is_string;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Argument;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Access;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs as ServerConfigs;


/**
 * Configuration of a Web App.
 *
 * Handed to `App->configure()` — at most one per call; none applies the
 * platform defaults. It carries every option of the underlying
 * `HTTP_Server_CLI\Configs` with the Web platform defaults filled in
 * (`host` `'0.0.0.0'`, `port` `8080`, `workers` `2`, `health` `'/health'`)
 * plus the three shell concerns: the global middleware stack, the extra
 * response resources and the deferred-response budget.
 *
 * Named arguments only: `$Named` is a guard slot no named call ever fills, so
 * a positional `new Configs('0.0.0.0', 8080, 2)` is rejected by the engine
 * (and flagged by static analysis) before it can silently bind the wrong
 * values.
 */
class Configs extends ServerConfigs
{
   // * Config
   /**
    * Global middleware stack — replaces the App default wholesale; `null` keeps it.
    *
    * @var null|array<int,Middleware>
    */
   public private(set) null|array $Middlewares;
   /**
    * Extra response resources (name => provider) — an explicit entry wins over
    * the Database/KV resource the App provides from the project configs.
    *
    * @var null|array<string,Closure>
    */
   public private(set) null|array $Resources;
   /** Seconds a deferred response may take before it is cancelled; `null` keeps the server default. */
   public private(set) null|int|float $deferredTimeout;


   /**
    * @param Argument $Named Guard slot — never pass it; it only rejects positional calls.
    * @param null|string $host Bind address (`'0.0.0.0'` by default).
    * @param null|int $port Listen port (`8080` by default).
    * @param null|int $workers Worker processes to fork (`2` by default).
    * @param null|array<string,mixed> $secure Secure SSL/TLS Stream Context options.
    * @param null|string $user User to drop privileges to after socket binding.
    * @param null|string $group Group to drop privileges to after socket binding.
    * @param null|AutoTLS $AutoTLS Auto-TLS runtime; mutually exclusive with `secure`.
    * @param null|Protocols $protocols Served HTTP protocol mode (`Auto`, `HTTP1`, `HTTP2`); defaults to `Protocols::Auto`.
    * @param null|bool $enableHTTP2 Deprecated (`1.5.0`, removed in `2.0.0`): use `protocols:` instead. `false` serves HTTP/1.x only; mutually exclusive with `protocols:`.
    * @param null|string $health Health endpoint path (`'/health'` by default); `null` disables it.
    * @param null|int $maxConnections Maximum established connections per worker.
    * @param null|int $maxConnectionsPerIP Maximum established connections per client IP.
    * @param null|int $headroom Selector entries each worker keeps free for its own dependency I/O.
    * @param null|int $connectionIdleTimeout Seconds of transport silence before a connection is closed.
    * @param null|int $maxWorkerPendingBytes Worker memory budget for unfinished inbound and outbound bytes.
    * @param int $maxRequests Dispatches after which a worker recycles (`0` = never).
    * @param float $jitter Spread of each worker's recycling limit, a fraction from `0` to `1`.
    * @param int|string $maxMemory Memory ceiling of a worker in bytes, or a size such as `"512M"`; `0` = none.
    * @param bool $collectors Register the transport and loop-lag probes in each worker (implied by `metrics`).
    * @param null|string $metrics Path of the built-in metrics endpoint (Prometheus text, e.g. `'/metrics'`), answered before the middleware stack; `null` keeps it off.
    * @param null|Access $Access Who may scrape `metrics` — socket peers and an optional Bearer token; `null` = this host's loopback addresses, no token.
    * @param array<array-key,mixed> $Listeners Additional HTTP listeners (`HTTP_Server_CLI\Configs\Listener`) served under the same master and worker pool.
    * @param null|array<array-key,mixed> $Middlewares Replaces the default middleware stack wholesale — every entry must be a Middleware.
    * @param null|array<array-key,mixed> $Resources Extra response resources, by name — every value must be a Closure factory.
    * @param null|int|float $deferredTimeout Seconds a deferred response may take before it is cancelled.
    *
    * @throws InvalidArgumentException When both `secure` and `AutoTLS` are given, on a
    *                                  stack entry that is not a Middleware, on a
    *                                  resource that is not a named Closure factory, or
    *                                  when `maxRequests` or `maxMemory` is negative,
    *                                  `maxMemory` is not a size, or `jitter` is outside
    *                                  `0`–`1`.
    */
   public function __construct (
      Argument $Named = Argument::Undefined,
      null|string $host = null,
      null|int $port = null,
      null|int $workers = null,
      #[SensitiveParameter] null|array $secure = null,
      null|string $user = null,
      null|string $group = null,
      null|AutoTLS $AutoTLS = null,
      null|Protocols $protocols = null,
      null|bool $enableHTTP2 = null,
      null|string $health = '/health',
      null|int $maxConnections = null,
      null|int $maxConnectionsPerIP = null,
      null|int $headroom = null,
      null|int $connectionIdleTimeout = null,
      null|int $maxWorkerPendingBytes = null,
      int $maxRequests = 0,
      float $jitter = 0.1,
      int|string $maxMemory = 0,
      bool $collectors = false,
      null|string $metrics = null,
      null|Access $Access = null,
      array $Listeners = [],
      null|array $Middlewares = null,
      null|array $Resources = null,
      null|int|float $deferredTimeout = null
   )
   {
      // ? Validate here, not at apply time — a stack entry that is not a
      //   Middleware would otherwise fail inside a worker, on its first request
      if ($Middlewares !== null) {
         foreach ($Middlewares as $index => $Middleware) {
            if ($Middleware instanceof Middleware === false) {
               throw new InvalidArgumentException(
                  "Middleware stack entry `{$index}` must be a Middleware."
               );
            }
         }
      }
      // ? Same contract as `Response\Configs`, enforced before the App merges
      //   the entries with the resources it provides itself
      if ($Resources !== null) {
         foreach ($Resources as $name => $Factory) {
            if (is_string($name) === false) {
               throw new InvalidArgumentException(
                  'Response resource definitions must be keyed by name.'
               );
            }
            if ($Factory instanceof Closure === false) {
               throw new InvalidArgumentException(
                  "Response resource definition `{$name}` must be a Closure factory."
               );
            }
         }
      }

      // ! Platform defaults — a socket option left out falls back instead of
      //   throwing, which is what makes `new Configs` alone a valid App setup.
      //   Newer optional server options reach the server only when set, so an
      //   older framework without them still takes every App Configs that
      //   leaves them out.
      $extras = [];
      if ($collectors === true) {
         $extras['collectors'] = true;
      }
      if ($metrics !== null) {
         $extras['metrics'] = $metrics;
      }
      if ($Access !== null) {
         $extras['Access'] = $Access;
      }
      if ($Listeners !== []) {
         $extras['Listeners'] = $Listeners;
      }
      parent::__construct(
         ...$extras,
         host: $host ?? '0.0.0.0',
         port: $port ?? 8080,
         workers: $workers ?? 2,
         secure: $secure,
         user: $user,
         group: $group,
         AutoTLS: $AutoTLS,
         protocols: $protocols,
         enableHTTP2: $enableHTTP2,
         health: $health,
         maxConnections: $maxConnections,
         maxConnectionsPerIP: $maxConnectionsPerIP,
         headroom: $headroom,
         connectionIdleTimeout: $connectionIdleTimeout,
         maxWorkerPendingBytes: $maxWorkerPendingBytes,
         maxRequests: $maxRequests,
         jitter: $jitter,
         maxMemory: $maxMemory
      );

      // * Config
      /** @var null|array<int,Middleware> $Middlewares — proved by the loop above */
      $this->Middlewares = $Middlewares;
      /** @var null|array<string,Closure> $Resources — proved by the loop above */
      $this->Resources = $Resources;
      $this->deferredTimeout = $deferredTimeout;
   }
}
