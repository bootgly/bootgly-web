<?php

namespace Web\App;


use function assert;
use function count;
use function ini_get;
use function ini_set;
use function is_array;
use function print_r;
use function property_exists;
use function str_contains;
use function str_repeat;
use function var_export;
use InvalidArgumentException;
use ReflectionParameter;
use ReflectionProperty;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use TypeError;

use Bootgly\ABI\Configs as Configuring;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Access;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs as ServerConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2_Only;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Configs as RequestConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Configs as ResponseConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\CSRF;
use Web\App;


/**
 * `App->configure()` takes typed Configs the way every WPI node does: one
 * `App\Configs` (named arguments only, platform defaults filled in) plus the
 * node Configs the server takes on its own, validated as a whole set before
 * anything is applied. The two node Configs the App composes itself are
 * refused when handed directly, naming `App\Configs` as the way.
 */
return new Test(
   description: 'It should enforce the Configs contract of App->configure()',
   test: function () {
      // ! Statics survive the suite: snapshot every one configure() writes
      $oldHealth = HTTP_Server_CLI::$health;
      $OldResponse = HTTP_Server_CLI::$Response ?? null;
      $OldDecoder = HTTP_Server_CLI::$Decoder ?? null;
      $OldHTTPProtocols = HTTP_Server_CLI::$protocols;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldModes = property_exists(HTTP_Server_CLI::class, 'modes') ? HTTP_Server_CLI::$modes : [];
      $oldDecoders = property_exists(TCP_Server_CLI::class, 'Decoders') ? TCP_Server_CLI::$Decoders : [];
      $oldListenerProtocols = property_exists(TCP_Server_CLI::class, 'ListenerProtocols') ? TCP_Server_CLI::$ListenerProtocols : [];
      $oldMaxConnections = HTTP_Server_CLI::$maxConnections;
      $oldMaxConnectionsPerIP = HTTP_Server_CLI::$maxConnectionsPerIP;
      $oldConnectionIdleTimeout = HTTP_Server_CLI::$connectionIdleTimeout;
      $oldHeadroom = TCP_Server_CLI::$headroom;
      $oldMaxWorkerPendingBytes = TCP_Server_CLI::$maxWorkerPendingBytes;
      $oldMaxRequests = TCP_Server_CLI::$maxRequests;
      $oldJitter = TCP_Server_CLI::$jitter;
      $oldMaxMemory = TCP_Server_CLI::$maxMemory;
      $oldDeferredTimeout = Response::$deferredTimeout;
      $oldMaxBodySize = Request::$maxBodySize;
      $OldProtocols = TCP_Server_CLI::$Protocols;
      $oldCollectors = property_exists(ServerConfigs::class, 'collectors') ? TCP_Server_CLI::$collectors : false;
      $oldMetrics = property_exists(ServerConfigs::class, 'metrics') ? HTTP_Server_CLI::$metrics : null;
      $OldAccess = property_exists(ServerConfigs::class, 'metrics') ? HTTP_Server_CLI::$Access : null;

      try {
         // @@ A) Positional construction never binds — the guard slot rejects it
         $thrown = null;
         try {
            // @phpstan-ignore-next-line — the point of the assertion
            new Configs('127.0.0.1', 8080, 1);
         }
         catch (TypeError $Thrown) {
            $thrown = $Thrown->getMessage();
         }

         yield assert(
            assertion: $thrown !== null && str_contains($thrown, '$Named'),
            description: 'a positional App Configs dies on the guard slot — '
               . var_export($thrown, true)
         );

         // @@ B) No Configs at all applies the platform defaults
         // ! The selector headroom and the worker pending budget an App leaves
         //   unset stay what the transport holds: start from what it holds in
         //   a fresh process, whatever an earlier case left behind
         TCP_Server_CLI::$headroom = new ReflectionProperty(TCP_Server_CLI::class, 'headroom')->getDefaultValue();
         TCP_Server_CLI::$maxWorkerPendingBytes = new ReflectionProperty(TCP_Server_CLI::class, 'maxWorkerPendingBytes')->getDefaultValue();
         $App = new App(Mode: Modes::Test);
         $App->configure();

         $workers = new ReflectionProperty(TCP_Server_CLI::class, 'workers')->getValue($App->Server);

         yield assert(
            assertion: $App->Server->host === '0.0.0.0'
               && $App->Server->port === 8080
               && $workers === 2
               && HTTP_Server_CLI::$health === '/health'
               && count($App->Middlewares) === 4,
            description: 'an empty configure() reaches the server with host 0.0.0.0, port 8080, workers 2 and /health — '
               . var_export([$App->Server->host, $App->Server->port, $workers, HTTP_Server_CLI::$health], true)
         );

         $defaults = [
            TCP_Server_CLI::$headroom, TCP_Server_CLI::$maxWorkerPendingBytes,
            TCP_Server_CLI::$maxRequests, TCP_Server_CLI::$jitter, TCP_Server_CLI::$maxMemory,
         ];
         $observed = var_export($defaults, true);

         yield assert(
            assertion: $defaults === [32, 67108864, 0, 0.1, 0],
            description: "an empty configure() keeps the selector headroom (32) and the worker pending budget (64 MiB) and recycles no worker (maxRequests 0, jitter 0.1, maxMemory 0) — {$observed}"
         );

         // @@ B2) Every option the App Configs carries reaches the server — one
         //     dropped slot in the composed ServerConfigs would be a silent loss
         $App->configure(new Configs(
            host: '127.0.0.1',
            port: 8097,
            workers: 3,
            secure: ['verify_peer' => false],
            protocols: Protocols::HTTP1,
            health: '/alive',
            maxConnections: 123,
            maxConnectionsPerIP: 45,
            connectionIdleTimeout: 67,
            headroom: 48,
            maxWorkerPendingBytes: 33554432,
            maxRequests: 5000,
            jitter: 0.25,
            maxMemory: '256M',
            deferredTimeout: 9,
            user: 'nobody-probe',
            group: 'nogroup-probe'
        ));
         $secure = new ReflectionProperty(TCP_Server_CLI::class, 'secure')->getValue($App->Server);
         $workers = new ReflectionProperty(TCP_Server_CLI::class, 'workers')->getValue($App->Server);
         $user = new ReflectionProperty(TCP_Server_CLI::class, 'user')->getValue($App->Server);
         $group = new ReflectionProperty(TCP_Server_CLI::class, 'group')->getValue($App->Server);
         $landed = [
            $App->Server->host, $App->Server->port, $workers, $secure['verify_peer'] ?? null,
            HTTP_Server_CLI::$protocols, HTTP_Server_CLI::$enableHTTP2, HTTP_Server_CLI::$health,
            HTTP_Server_CLI::$maxConnections, HTTP_Server_CLI::$maxConnectionsPerIP, HTTP_Server_CLI::$connectionIdleTimeout,
            Response::$deferredTimeout, $user, $group,
            TCP_Server_CLI::$headroom, TCP_Server_CLI::$maxWorkerPendingBytes,
            TCP_Server_CLI::$maxRequests, TCP_Server_CLI::$jitter, TCP_Server_CLI::$maxMemory,
         ];

         yield assert(
            assertion: $landed === [
               '127.0.0.1', 8097, 3, false, Protocols::HTTP1, false, '/alive', 123, 45, 67, 9, 'nobody-probe', 'nogroup-probe',
               48, 33554432, 5000, 0.25, 268435456,
            ],
            description: 'host, port, workers, secure, protocols, enableHTTP2, health, maxConnections, maxConnectionsPerIP, connectionIdleTimeout, '
               . 'deferredTimeout, user, group, headroom, maxWorkerPendingBytes, maxRequests, jitter and maxMemory '
               . 'must all land on the server — ' . var_export($landed, true)
         );

         // @@ B2b) AutoTLS travels too: the server refuses, before any I/O, an
         //     Auto-TLS whose validation port is the server port — a dropped slot
         //     would make the very shape the docs teach a silent no-op
         $refused = null;
         try {
            $App->configure(new Configs(port: 80, workers: 1, AutoTLS: new AutoTLS(domains: ['probe.test'], email: 'probe@probe.test', port: 80)));
         }
         catch (RuntimeException $Exception) {
            $refused = $Exception->getMessage();
         }

         yield assert(
            assertion: $refused !== null && str_contains($refused, 'Auto-TLS'),
            description: 'an AutoTLS handed through App Configs must reach the server (refused here on the port clash) — '
               . var_export($refused, true)
         );

         // @@ B3) A later call that only forwards a node Configs refines — the
         //     transport last applied stays as it was
         $App->configure(new RequestConfigs(maxBodySize: 1234));

         yield assert(
            assertion: $App->Server->host === '127.0.0.1' && $App->Server->port === 8097
               && HTTP_Server_CLI::$health === '/alive' && HTTP_Server_CLI::$protocols === Protocols::HTTP1
               && HTTP_Server_CLI::$enableHTTP2 === false
               && Request::$maxBodySize === 1234,
            description: 'a node-only configure() must not reset the transport to the platform defaults — '
               . var_export([$App->Server->host, $App->Server->port, HTTP_Server_CLI::$health, HTTP_Server_CLI::$protocols, Request::$maxBodySize], true)
         );

         // @@ B3b) `protocols: Protocols::HTTP2` installs Decoder_HTTP2_Only and sets ALPN h2,
         //     deprecated `enableHTTP2: false` still resolves HTTP1 without h2 ALPN, and
         //     supplying both is refused
         $App->configure(new Configs(port: 8097, workers: 1, secure: ['verify_peer' => false], protocols: Protocols::HTTP2));
         $secureH2 = new ReflectionProperty(TCP_Server_CLI::class, 'secure')->getValue($App->Server);
         yield assert(
            assertion: HTTP_Server_CLI::$protocols === Protocols::HTTP2
               && HTTP_Server_CLI::$enableHTTP2 === true
               && HTTP_Server_CLI::$Decoder instanceof Decoder_HTTP2_Only
               && ($secureH2['alpn_protocols'] ?? null) === 'h2',
            description: 'protocols: Protocols::HTTP2 reaches the server, installs Decoder_HTTP2_Only, and advertises h2 ALPN'
         );

         $App->configure(new Configs(port: 8097, workers: 1, secure: ['verify_peer' => false], enableHTTP2: false));
         $secureH1 = new ReflectionProperty(TCP_Server_CLI::class, 'secure')->getValue($App->Server);
         yield assert(
            assertion: HTTP_Server_CLI::$protocols === Protocols::HTTP1
               && HTTP_Server_CLI::$enableHTTP2 === false
               && isset($secureH1['alpn_protocols']) === false,
            description: 'deprecated enableHTTP2: false still maps to Protocols::HTTP1 without h2 ALPN'
         );

         $thrown = null;
         try {
            new Configs(protocols: Protocols::HTTP2, enableHTTP2: false);
         }
         catch (InvalidArgumentException $Thrown) {
            $thrown = $Thrown->getMessage();
         }
         yield assert(
            assertion: $thrown !== null && str_contains($thrown, 'protocols'),
            description: 'passing both protocols and enableHTTP2 is rejected at new — ' . var_export($thrown, true)
         );

         // @@ B4) A later App Configs without Middlewares keeps a stack the
         //     project extended in the meantime — the memo never replays it
         $App->configure(new Configs(port: 8097, workers: 1, Middlewares: [new CSRF]));
         $App->Middlewares[] = new CSRF;
         $App->configure(new RequestConfigs(maxBodySize: 2048));

         yield assert(
            assertion: count($App->Middlewares) === 2 && Request::$maxBodySize === 2048,
            description: 'a node-only configure() must leave a stack extended after the last App Configs untouched — '
               . count($App->Middlewares)
         );

         // @@ C) `health: null` disables the endpoint explicitly
         $App->configure(new Configs(health: null));

         yield assert(
            assertion: HTTP_Server_CLI::$health === null,
            description: 'health: null switches the built-in endpoint off — '
               . var_export(HTTP_Server_CLI::$health, true)
         );

         // @@ D) A node Configs the server takes on its own is forwarded verbatim
         $App->configure(
            new RequestConfigs(maxBodySize: 4321),
            new Configs(port: 8099, workers: 1)
         );

         yield assert(
            assertion: Request::$maxBodySize === 4321 && $App->Server->port === 8099,
            description: 'Request\Configs travels to the server, in any order — '
               . var_export([Request::$maxBodySize, $App->Server->port], true)
         );

         // @@ E) Explicit response resources reach the server registry
         $App->configure(
            new Configs(
               port: 8099,
               workers: 1,
               Resources: ['Probe' => static fn (object $Context): object => $Context]
            )
         );

         yield assert(
            assertion: isSet(HTTP_Server_CLI::$Response->Resources->definitions['Probe']) === true,
            description: 'Resources are composed into the Response Configs the App builds'
         );

         // @@ F) The same Configs class twice is rejected before anything is applied
         $CSRF = new CSRF;

         $thrown = null;
         try {
            $App->configure(
               new Configs(port: 1, workers: 1, Middlewares: [$CSRF]),
               new Configs(port: 2, workers: 1)
            );
         }
         catch (InvalidArgumentException $Thrown) {
            $thrown = $Thrown->getMessage();
         }

         yield assert(
            assertion: $thrown !== null
               && str_contains($thrown, 'received two')
               && $App->Server->port === 8099
               && $App->Middlewares !== [$CSRF],
            description: 'a repeated App Configs leaves the server and the stack untouched — '
               . var_export($thrown, true)
         );

         // @@ G) The node Configs the App composes itself are refused, naming
         //       App\Configs as the way in — the whole set is dropped with them
         foreach ([new ServerConfigs(host: '127.0.0.1', port: 3, workers: 1), new ResponseConfigs(deferredTimeout: 1)] as $Composed) {
            $thrown = null;
            try {
               $App->configure(
                  new Configs(port: 4, workers: 1, Middlewares: [$CSRF]),
                  $Composed
               );
            }
            catch (InvalidArgumentException $Thrown) {
               $thrown = $Thrown->getMessage();
            }

            yield assert(
               assertion: $thrown !== null
                  && str_contains($thrown, $Composed::class)
                  && str_contains($thrown, Configs::class)
                  && $App->Server->port === 8099
                  && $App->Middlewares !== [$CSRF],
               description: 'a composed node Configs is refused and its batch never applied — '
                  . var_export($thrown, true)
            );
         }

         // @@ H) A Configs this shell does not know is rejected
         $Foreign = new class implements Configuring {};

         $thrown = null;
         try {
            $App->configure($Foreign);
         }
         catch (InvalidArgumentException $Thrown) {
            $thrown = $Thrown->getMessage();
         }

         yield assert(
            assertion: $thrown !== null && str_contains($thrown, 'does not accept'),
            description: 'an unsupported Configs is rejected — ' . var_export($thrown, true)
         );

         // @@ I) A stack entry that is not a Middleware is refused at construction
         $thrown = null;
         try {
            new Configs(Middlewares: [$CSRF, 'not-a-middleware']);
         }
         catch (InvalidArgumentException $Thrown) {
            $thrown = $Thrown->getMessage();
         }

         yield assert(
            assertion: $thrown !== null && str_contains($thrown, 'must be a Middleware'),
            description: 'an invalid stack entry is rejected at new — ' . var_export($thrown, true)
         );

         // @@ J) A resource that is not a Closure factory is refused at construction
         $thrown = null;
         try {
            new Configs(Resources: ['bad' => 'not-a-closure']);
         }
         catch (InvalidArgumentException $Thrown) {
            $thrown = $Thrown->getMessage();
         }

         yield assert(
            assertion: $thrown !== null && str_contains($thrown, 'Closure factory'),
            description: 'an invalid resource factory is rejected at new — ' . var_export($thrown, true)
         );

         // @@ K) One TLS source only — the node guard survives the subclass
         $thrown = null;
         try {
            new Configs(
               secure: ['local_cert' => '/dev/null'],
               AutoTLS: new AutoTLS(domains: ['bootgly.test'], email: 'a@bootgly.test')
            );
         }
         catch (InvalidArgumentException $Thrown) {
            $thrown = $Thrown->getMessage();
         }

         yield assert(
            assertion: $thrown !== null && str_contains($thrown, 'never both'),
            description: 'a manual context and Auto-TLS cannot both own the transport — '
               . var_export($thrown, true)
         );

         // @@ L) The observability options travel to the server — only when
         //     set, so a framework without them takes every other App Configs
         // ? Skipped only on a framework older than the collectors (pre-1.4):
         //   a renamed `metrics` must fail here, never go vacuous
         yield assert(
            assertion: property_exists(ServerConfigs::class, 'metrics')
               || property_exists(ServerConfigs::class, 'collectors') === false,
            description: 'a framework with the transport collectors has the metrics endpoint — L) runs'
         );
         if (property_exists(ServerConfigs::class, 'metrics')) {
            $Access = new Access(allow: ['10.0.0.0/8'], token: str_repeat('k', 40));
            $App = new App(Mode: Modes::Test);
            $App->configure(new Configs(port: 8098, metrics: '/internal/metrics', Access: $Access));

            yield assert(
               assertion: HTTP_Server_CLI::$metrics === '/internal/metrics'
                  && HTTP_Server_CLI::$Access === $Access
                  && TCP_Server_CLI::$collectors === true,
               description: 'metrics and Access reach the server; collectors follow metrics'
            );

            $App->configure(new Configs(port: 8098, collectors: true));
            yield assert(
               assertion: HTTP_Server_CLI::$metrics === null && HTTP_Server_CLI::$Access === null
                  && TCP_Server_CLI::$collectors === true,
               description: 'collectors alone reach the server; no metrics endpoint'
            );

            $App->configure(new Configs(port: 8098));
            yield assert(
               assertion: HTTP_Server_CLI::$metrics === null && TCP_Server_CLI::$collectors === false,
               description: 'left out, the metrics endpoint and the collectors stay off'
            );

            $thrown = null;
            try {
               new Configs(Access: $Access);
            }
            catch (InvalidArgumentException $Thrown) {
               $thrown = $Thrown->getMessage();
            }
            yield assert(
               assertion: $thrown !== null && str_contains($thrown, 'metrics'),
               description: 'an Access without metrics is refused by the node guard — ' . var_export($thrown, true)
            );
         }

         // @@ M) Multi-listener `Listeners:` travels to the server — extra ports,
         //     inherited host, per-listener TLS and protocols, refinement, reset,
         //     constructor validation and #[SensitiveParameter] on $secure
         yield assert(
            assertion: property_exists(ServerConfigs::class, 'Listeners')
               || property_exists(ServerConfigs::class, 'metrics') === false,
            description: 'a framework with metrics supports multi-listener Listeners — M) runs'
         );
         if (property_exists(ServerConfigs::class, 'Listeners')) {
            $App = new App(Mode: Modes::Test);
            $App->configure(new Configs(
               host: '127.0.0.1',
               port: 8098,
               workers: 1,
               Listeners: [
                  new Listener(port: 8099, secure: ['verify_peer' => false], protocols: Protocols::HTTP1),
                  new Listener(port: 8100, protocols: Protocols::HTTP2),
               ]
            ));
            /** @var list<array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}> $listeners */
            $listeners = new ReflectionProperty(TCP_Server_CLI::class, 'listeners')->getValue($App->Server);

            yield assert(
               assertion: count($listeners) === 3
                  && $listeners[0]['host'] === '127.0.0.1' && $listeners[0]['port'] === 8098 && $listeners[0]['scheme'] === 'http'
                  && $listeners[1]['host'] === '127.0.0.1' && $listeners[1]['port'] === 8099 && $listeners[1]['scheme'] === 'https'
                  && $listeners[2]['host'] === '127.0.0.1' && $listeners[2]['port'] === 8100 && $listeners[2]['scheme'] === 'http'
                  && HTTP_Server_CLI::$Decoder instanceof Decoder_
                  && (TCP_Server_CLI::$Decoders[2] ?? null) instanceof Decoder_HTTP2_Only
                  && HTTP_Server_CLI::$modes === [0 => Protocols::Auto, 1 => Protocols::HTTP1, 2 => Protocols::HTTP2],
               description: 'Listeners reach the server with inherited host, per-listener schemes, modes, and entry decoders'
            );

            // @ Node-only configure() refines without dropping memoized Listeners
            $App->configure(new RequestConfigs(maxBodySize: 5432));
            /** @var list<array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}> $refined */
            $refined = new ReflectionProperty(TCP_Server_CLI::class, 'listeners')->getValue($App->Server);
            yield assert(
               assertion: count($refined) === 3
                  && Request::$maxBodySize === 5432
                  && HTTP_Server_CLI::$modes === [0 => Protocols::Auto, 1 => Protocols::HTTP1, 2 => Protocols::HTTP2],
               description: 'a subsequent node-only RequestConfigs keeps memoized multi-listener Listeners intact'
            );

            // @ Reconfiguring without Listeners resets back to single-listener cleanly
            $App->configure(new Configs(host: '127.0.0.1', port: 8098, workers: 1));
            /** @var list<array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}> $reset */
            $reset = new ReflectionProperty(TCP_Server_CLI::class, 'listeners')->getValue($App->Server);
            yield assert(
               assertion: count($reset) === 1
                  && HTTP_Server_CLI::$modes === []
                  && TCP_Server_CLI::$Decoders === [],
               description: 'reconfiguring App without Listeners resets back to single-listener state'
            );

            $thrown = null;
            try {
               new Configs(
                  host: '127.0.0.1',
                  port: 8098,
                  Listeners: [new Listener(port: 8098)]
               );
            }
            catch (InvalidArgumentException $Thrown) {
               $thrown = $Thrown->getMessage();
            }
            yield assert(
               assertion: $thrown !== null && str_contains($thrown, '8098'),
               description: 'a listener colliding with the primary port is rejected at new Configs — ' . var_export($thrown, true)
            );

            // @ #[SensitiveParameter] keeps secure passphrase out of Configs::__construct() traces
            $SecureParam = new ReflectionParameter([Configs::class, '__construct'], 'secure');
            $hasSensitive = $SecureParam->getAttributes(SensitiveParameter::class) !== [];
            $securePos = $SecureParam->getPosition();
            $oldIgnore = ini_get('zend.exception_ignore_args');
            $oldMaxLen = ini_get('zend.exception_string_param_max_len');
            ini_set('zend.exception_ignore_args', '0');
            ini_set('zend.exception_string_param_max_len', '1000000');
            $passphrase = 'SYNTH-WEB-APP-PASSPHRASE-4.2';
            $traceDump = '';
            $frameRedacted = false;
            try {
               new Configs(
                  host: '127.0.0.1',
                  port: 8098,
                  secure: ['local_cert' => '/dev/null', 'passphrase' => $passphrase],
                  maxRequests: -1
               );
            }
            catch (InvalidArgumentException $Thrown) {
               $Trace = $Thrown->getTrace();
               $traceDump = print_r($Trace, true);
               foreach ($Trace as $Frame) {
                  if (($Frame['class'] ?? '') === Configs::class && $Frame['function'] === '__construct') {
                     $Arg = $Frame['args'][$securePos] ?? null;
                     $val = $Arg instanceof SensitiveParameterValue ? $Arg->getValue() : null;
                     $frameRedacted = is_array($val) && ($val['passphrase'] ?? null) === $passphrase;
                     break;
                  }
               }
            }
            finally {
               ini_set('zend.exception_ignore_args', (string) $oldIgnore);
               ini_set('zend.exception_string_param_max_len', (string) $oldMaxLen);
            }
            yield assert(
               assertion: $hasSensitive
                  && $frameRedacted
                  && $traceDump !== ''
                  && str_contains($traceDump, $passphrase) === false,
               description: 'Web\\App\\Configs::__construct($secure) marks #[SensitiveParameter], wraps the frame arg in SensitiveParameterValue, and keeps passphrase out of print_r(getTrace())'
            );
         }
      }
      finally {
         if (property_exists(HTTP_Server_CLI::class, 'modes')) {
            HTTP_Server_CLI::$modes = $oldModes;
         }
         if (property_exists(TCP_Server_CLI::class, 'Decoders')) {
            TCP_Server_CLI::$Decoders = $oldDecoders;
         }
         if (property_exists(TCP_Server_CLI::class, 'ListenerProtocols')) {
            TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         }
         if (property_exists(ServerConfigs::class, 'metrics')) {
            HTTP_Server_CLI::$metrics = $oldMetrics;
            HTTP_Server_CLI::$Access = $OldAccess;
         }
         if (property_exists(ServerConfigs::class, 'collectors')) {
            TCP_Server_CLI::$collectors = $oldCollectors;
         }
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$protocols = $OldHTTPProtocols;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$Decoder = $OldDecoder;
         HTTP_Server_CLI::$maxConnections = $oldMaxConnections;
         HTTP_Server_CLI::$maxConnectionsPerIP = $oldMaxConnectionsPerIP;
         HTTP_Server_CLI::$connectionIdleTimeout = $oldConnectionIdleTimeout;
         TCP_Server_CLI::$headroom = $oldHeadroom;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxWorkerPendingBytes;
         TCP_Server_CLI::$maxRequests = $oldMaxRequests;
         TCP_Server_CLI::$jitter = $oldJitter;
         TCP_Server_CLI::$maxMemory = $oldMaxMemory;
         Response::$deferredTimeout = $oldDeferredTimeout;
         Request::$maxBodySize = $oldMaxBodySize;
         TCP_Server_CLI::$Protocols = $OldProtocols;
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
      }
   }
);
