<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Service Name
    |--------------------------------------------------------------------------
    |
    | This name uniquely identifies your service across the application. It
    | is included in published events and used by other services when
    | making requests to this service.
    |
    */

    'name' => env('SERVICE_NAME', 'app'),

    /*
    |--------------------------------------------------------------------------
    | Service Discovery
    |--------------------------------------------------------------------------
    |
    | Here you may define the URL pattern used to resolve other services.
    | The {service} placeholder will be replaced with the service name.
    | For example, you may use "http://{service}:8000".
    |
    */

    'url' => env('SERVICE_DISCOVERY_PATTERN', 'http://{service}'),

    /*
    |--------------------------------------------------------------------------
    | Service Peers
    |--------------------------------------------------------------------------
    |
    | Here you may specify services that have their own URLs. These services
    | are synchronized alongside those listed in the manifest configuration.
    | Entries with an empty URL will be ignored.
    |
    */

    'peers' => [
        // 'catalog' => env('CATALOG_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeouts
    |--------------------------------------------------------------------------
    |
    | These options determine how long, in seconds, the HTTP client will
    | wait for a request to complete or a connection to be established.
    |
    */

    'timeout' => env('SERVICE_TIMEOUT', 30),

    'connect_timeout' => env('SERVICE_CONNECT_TIMEOUT', 5),

    /*
    |--------------------------------------------------------------------------
    | Cache Store
    |--------------------------------------------------------------------------
    |
    | This cache store is used for service manifests and idempotent requests.
    | It must be shared by all service instances and support atomic locks.
    |
    | Supported stores include Redis, Memcached, DynamoDB, and database.
    |
    */

    'cache' => [
        'store' => env('SERVICE_CACHE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Service Manifests
    |--------------------------------------------------------------------------
    |
    | Here you may configure which routes are published by this service
    | and how often the gateway synchronizes the manifests of other
    | services.
    |
    */

    'manifest' => [

        // The manifest lifetime in seconds. Set to zero to cache indefinitely.
        // A nonzero lifetime should exceed the synchronization interval.
        // Expired manifests make their gateway routes unavailable.
        'ttl' => env('SERVICE_MANIFEST_TTL', 0),

        // Accepts a URI prefix, a comma-separated list, or an array.
        // An empty value will publish all routes.
        'prefix' => env('SERVICE_MANIFEST_PREFIX', 'api'),

        // The services whose manifests should be synchronized.
        'services' => array_filter(array_map(
            trim(...),
            explode(',', (string) env('SERVICE_MANIFEST_SERVICES', ''))
        )),

        // The synchronization interval in minutes. Set to zero to disable
        // scheduled synchronization and run "microservice:sync" manually.
        'sync_interval' => env('SERVICE_MANIFEST_SYNC_INTERVAL', 5),

    ],

    /*
    |--------------------------------------------------------------------------
    | Request Idempotency
    |--------------------------------------------------------------------------
    |
    | These options control how responses are cached for repeated requests
    | sharing the same X-Request-Id header, HTTP method, and request path.
    |
    */

    'idempotency' => [

        // The number of seconds to retain a response.
        'ttl' => env('SERVICE_IDEMPOTENCY_TTL', 86400),

        // The lock lifetime in seconds should cover the request duration.
        'lock_timeout' => env('SERVICE_IDEMPOTENCY_LOCK_TIMEOUT', 10),

        // The maximum response size in bytes. Zero removes the size limit.
        // Larger and streamed responses are never cached.
        'max_body_size' => env('SERVICE_IDEMPOTENCY_MAX_BODY_SIZE', 1048576),

    ],

    /*
    |--------------------------------------------------------------------------
    | Bridge Extension
    |--------------------------------------------------------------------------
    |
    | When enabled, services with the bridge extension installed may exchange
    | responses using binary frames instead of JSON.
    |
    */

    'bridge' => extension_loaded('bridge') && env('SERVICE_BRIDGE', true),

    /*
    |--------------------------------------------------------------------------
    | Distributed Tracing
    |--------------------------------------------------------------------------
    |
    | Here you may enable the propagation of W3C traceparent and tracestate
    | headers on outgoing requests. The LogContext middleware also allows
    | request durations to be included in the Server-Timing header.
    |
    */

    'tracing' => [
        'enabled' => env('SERVICE_TRACING_ENABLED', true),
        'timings' => env('SERVICE_TIMINGS_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Gateway Proxy
    |--------------------------------------------------------------------------
    |
    | These options determine which request headers are forwarded to
    | downstream services and which response headers are removed before
    | the response is returned to the client.
    |
    */

    'proxy' => [

        // X-Request-Id is always forwarded. Include Authorization when
        // downstream services authenticate the user themselves.
        'forward_headers' => [
            'Accept-Language',
        ],

        // Connection-related headers are always removed.
        'strip_headers' => [
            'Access-Control-Allow-Origin',
            'Access-Control-Allow-Methods',
            'Access-Control-Allow-Headers',
            'Access-Control-Allow-Credentials',
            'Access-Control-Expose-Headers',
            'Access-Control-Max-Age',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Message Bus
    |--------------------------------------------------------------------------
    |
    | Here you may configure the RabbitMQ message bus used to publish and
    | consume events across your services. Disabling the bus prevents
    | events from being published and listeners from starting.
    |
    */

    'bus' => [

        'enabled' => env('MESSAGE_BUS_ENABLED', true),

        /*
        |----------------------------------------------------------------------
        | Event Publishing
        |----------------------------------------------------------------------
        |
        | Events are published to a topic exchange. Publishing fails when
        | no queue is bound to the event type. Connection failures may be
        | retried, while unroutable events are never retried.
        |
        */

        'exchange' => env('MESSAGE_BUS_EXCHANGE', 'events'),

        // The number of seconds to wait for broker confirmation.
        'confirm_timeout' => (int) env('MESSAGE_BUS_CONFIRM_TIMEOUT', 5),

        // The maximum number of attempts, including the initial attempt.
        'publish_attempts' => (int) env('MESSAGE_BUS_PUBLISH_ATTEMPTS', 2),

        // The idle time in seconds before reopening a publishing connection.
        'max_idle' => (int) env('MESSAGE_BUS_MAX_IDLE', 60),

        /*
        |----------------------------------------------------------------------
        | Database Transactions
        |----------------------------------------------------------------------
        |
        | When enabled, events are published only after the current database
        | transaction has committed. Events dispatched within a transaction
        | that is rolled back will be discarded.
        |
        */

        'after_commit' => env('MESSAGE_BUS_AFTER_COMMIT', true),

        /*
        |----------------------------------------------------------------------
        | RabbitMQ Connection
        |----------------------------------------------------------------------
        |
        | This connection is shared by event publishers and listeners. The
        | heartbeat interval and connection timeout are defined in seconds.
        |
        */

        'connection' => [
            'host' => env('RABBITMQ_HOST', '127.0.0.1'),
            'port' => (int) env('RABBITMQ_PORT', 5672),
            'user' => env('RABBITMQ_USER', 'guest'),
            'password' => env('RABBITMQ_PASSWORD', 'guest'),
            'vhost' => env('RABBITMQ_VHOST', '/'),
            'heartbeat' => (int) env('RABBITMQ_HEARTBEAT', 60),
            'connection_timeout' => (int) env('RABBITMQ_TIMEOUT', 10),
            'secure' => env('RABBITMQ_SECURE', false),

            // Leave certificate paths unset to use the system trust store
            // without providing a client certificate.
            'ssl' => [
                'cafile' => env('RABBITMQ_SSL_CAFILE'),
                'local_cert' => env('RABBITMQ_SSL_LOCALCERT'),
                'local_pk' => env('RABBITMQ_SSL_LOCALKEY'),
                'passphrase' => env('RABBITMQ_SSL_PASSPHRASE'),
                'verify_peer' => env('RABBITMQ_SSL_VERIFY_PEER', true),
                'verify_peer_name' => env('RABBITMQ_SSL_VERIFY_PEER_NAME', true),
            ],
        ],

        /*
        |----------------------------------------------------------------------
        | Dead Letter Queues
        |----------------------------------------------------------------------
        |
        | Rejected messages are routed to a queue named {service}.{type}.dlq.
        | When disabled, rejected messages are discarded. Changing this
        | option may require recreating existing queues.
        |
        */

        'dead_letter' => [
            'enabled' => env('MESSAGE_BUS_DLQ_ENABLED', true),
            'exchange' => env('MESSAGE_BUS_DLQ_EXCHANGE', 'events.dlx'),
        ],

        /*
        |----------------------------------------------------------------------
        | Inactive Bindings
        |----------------------------------------------------------------------
        |
        | You may automatically remove bindings for events without active
        | handlers. Queues and their messages are preserved, and bindings
        | are restored when a handler becomes available.
        |
        */

        'unbind_inactive' => env('MESSAGE_BUS_UNBIND_INACTIVE', false),

        /*
        |----------------------------------------------------------------------
        | Message Handlers
        |----------------------------------------------------------------------
        |
        | Here you may explicitly register MessageHandler classes in addition
        | to those discovered within your application. You may also provide
        | an array of directories or disable discovery entirely.
        |
        */

        'handlers' => [
            //
        ],

        'discover' => env('MESSAGE_BUS_DISCOVER', true),

    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Heartbeat
    |--------------------------------------------------------------------------
    |
    | The queue worker touches this file before each poll and whenever a job
    | starts. You may use it to monitor worker health with a liveness probe.
    | Leave this option empty to disable the heartbeat.
    |
    */

    'queue' => [
        'heartbeat' => env('QUEUE_WORKER_HEARTBEAT'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Service Logs
    |--------------------------------------------------------------------------
    |
    | Here you may configure the recent service activity stored in Redis
    | and available through the /microservice/logs endpoint. This includes
    | application logs, queries, jobs, scheduled tasks, and service calls.
    |
    */

    'logs' => [

        'enabled' => env('SERVICE_LOGS_ENABLED', env('APP_ENV') !== 'testing'),

        'connection' => env('SERVICE_LOGS_REDIS_CONNECTION', 'default'),

        // The maximum number of records retained for each activity type.
        'max_records' => (int) env('SERVICE_LOGS_MAX_RECORDS', 1000),

        'level' => env('LOG_LEVEL', 'debug'),

        // Queries reaching this duration in milliseconds are logged as
        // warnings. Faster queries are logged at the debug level.
        'slow_query' => (int) env('SERVICE_LOGS_SLOW_QUERY', 100),

        /*
        |----------------------------------------------------------------------
        | Log Components
        |----------------------------------------------------------------------
        |
        | Here you may assign component names to Artisan commands. Other
        | commands are recorded by name, while web requests are recorded
        | under the "app" component.
        |
        */

        'components' => [
            'octane:start' => 'app',
            'queue:work' => 'worker',
            'microservice:listen' => 'listener',
            'schedule:work' => 'scheduler',
            'schedule:run' => 'scheduler',
        ],

    ],

];
