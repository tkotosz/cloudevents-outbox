# tkotosz/cloudevents-outbox

[![License](https://poser.pugx.org/tkotosz/cloudevents-outbox/license)](https://packagist.org/packages/tkotosz/cloudevents-outbox)
[![Latest Stable Version](https://poser.pugx.org/tkotosz/cloudevents-outbox/version)](https://packagist.org/packages/tkotosz/cloudevents-outbox)
[![CI](https://github.com/tkotosz/cloudevents-outbox/actions/workflows/ci.yml/badge.svg)](https://github.com/tkotosz/cloudevents-outbox/actions/workflows/ci.yml)

Record [CloudEvents](https://cloudevents.io/) through a
[transactional outbox](https://microservices.io/patterns/data/transactional-outbox.html): the
event is stored in the same database transaction as the change it describes, so the two are
saved together or not at all, and a worker sends it to the message broker afterwards.

- **A framework-free core.** `EventRecorder` builds the event (a time-ordered UUIDv7 id, the
  source, the time in UTC, JSON data) and hands it to an `Outbox`, an interface with one
  method.
- **Extension attributes from providers,** read when the event is recorded. `TraceContext`
  adds the current OpenTelemetry trace as `traceparent`, so whoever handles the event
  continues the trace of the change.
- **A Symfony Messenger adapter.** The outbox as a Messenger transport, a serializer that
  keeps messages plain CloudEvents JSON (readable by consumers in any language), and a
  handler that forwards events to an AMQP broker with the event type as the routing key.
- **A PDO and AMQP adapter, for an application without a framework.** The outbox as a table of
  the application's own database, a relay sending it to RabbitMQ, a consumer handing events to a
  handler, and deduplication by event id.

It builds on [cloudevents/sdk-php](https://github.com/cloudevents/sdk-php),
open-telemetry/api, psr/clock and thecodingmachine/safe. The Messenger adapter needs
symfony/messenger (and symfony/amqp-messenger for forwarding), the PDO adapter the PDO
extension, the AMQP adapter the `amqp` extension; the package only suggests them.

```sh
composer require tkotosz/cloudevents-outbox
```

PHP 8.4 or later.

## Usage

```php
<?php

use CloudEvents\V1\CloudEventInterface;
use Tkotosz\CloudEventsOutbox\EventRecorder;
use Tkotosz\CloudEventsOutbox\Outbox;
use Tkotosz\CloudEventsOutbox\TraceContext;

require 'vendor/autoload.php';

// An outbox stores the event in the database, in the transaction of the change. This one prints it.
$outbox = new class implements Outbox {
    public function store(CloudEventInterface $event): void
    {
        echo $event->getSource(), ' ', $event->getType(), ' ', $event->getSubject(), ' ', json_encode($event->getData()), "\n";
    }
};

$events = new EventRecorder($outbox, source: 'shop', extensionProviders: [new TraceContext()]);

// Inside the transaction that places the order:
$events->record('shop.order.placed', 'order-1', ['id' => 'order-1']);
```

```text
shop shop.order.placed order-1 {"id":"order-1"}
```

`record()` also returns the event. Its id is a UUIDv7 (it sorts by time), its time is the
clock's (`clock:` takes any PSR-20 clock), and its extension attributes come from the
`extensionProviders`: each is an `ExtensionProvider` returning name => value pairs (`null`
leaves an attribute out; when two providers give the same name, the first wins).

### Without Messenger

Implement `Outbox` with an `INSERT` into an outbox table on the connection the change uses,
inside its transaction; a worker reads that table, publishes each event and marks it sent.

## With Symfony Messenger

The outbox is a Doctrine transport on the application's own database connection; the worker
consumes it and forwards each event to the broker transport.

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            outbox:
                dsn: 'doctrine://default?queue_name=outbox'
                serializer: Tkotosz\CloudEventsOutbox\Messenger\CloudEventSerializer
            events:
                dsn: '%env(MESSAGE_BROKER_DSN)%' # amqp://…/%2f/events
                serializer: Tkotosz\CloudEventsOutbox\Messenger\CloudEventSerializer
                options:
                    exchange: { name: events, type: topic }
                    queues: []
        routing:
            Tkotosz\CloudEventsOutbox\Messenger\CloudEventMessage: outbox
```

```yaml
# config/services.yaml
services:
    Tkotosz\CloudEventsOutbox\Messenger\CloudEventSerializer: ~
    Tkotosz\CloudEventsOutbox\Messenger\MessengerOutbox:
        arguments: ['@messenger.default_bus', '@doctrine.dbal.default_connection']
    Tkotosz\CloudEventsOutbox\EventRecorder:
        arguments:
            $outbox: '@Tkotosz\CloudEventsOutbox\Messenger\MessengerOutbox'
            $source: 'shop'
            $extensionProviders: ['@Tkotosz\CloudEventsOutbox\TraceContext']
    Tkotosz\CloudEventsOutbox\TraceContext: ~
    # The worker: from the outbox transport only, so forwarded events are not handled again.
    Tkotosz\CloudEventsOutbox\Messenger\ForwardToBroker:
        arguments: ['@messenger.default_bus', 'events', '@logger']
        tags: [{ name: messenger.message_handler, from_transport: outbox }]
```

The worker runs `bin/console messenger:consume outbox`.

- **`MessengerOutbox`** dispatches a `CloudEventMessage`. Given the database connection, it
  throws `RecordedOutsideTransaction` when no transaction is open, where the change and its
  event could be saved apart.
- **`CloudEventSerializer`** writes the CloudEvent as its structured-mode JSON (the message
  body is the event itself) and the `traceparent` header. Of Messenger's stamps it keeps
  only the retry count (as JSON in the `X-Message-Redelivery` header), so a failing message
  is retried up to the transport's `max_retries` and then goes to the failure transport.
  Leave the failure transport on Messenger's default serializer: it keeps the stamps that
  describe the failure.
- **`ForwardToBroker`** sends to the named transport with the event type as the AMQP routing
  key, inside a "publish &lt;type&gt;" producer span that continues the recorded trace; the
  sent event carries that span as its `traceparent` (and `tracestate`), and a failed send
  marks the span as an error. The span comes from the global tracer provider unless one is
  passed as `$tracerProvider`; without an OpenTelemetry SDK it is a no-op and the event
  keeps its recorded trace context.

## Without a framework: PDO and AMQP

For an application without Symfony Messenger (one built with Turnout, or plain PHP): the outbox
is a table of the application's own database, written through its PDO connection; a worker
relays the stored events to RabbitMQ and consumes the events the application listens to. The
AMQP classes need the PHP extension `amqp`.

```sql
-- the application's migration (PostgreSQL and SQLite as written)
CREATE TABLE outbox (
    id VARCHAR(36) PRIMARY KEY,
    type VARCHAR(255) NOT NULL,
    event TEXT NOT NULL,
    recorded_at VARCHAR(32) NOT NULL
);
CREATE TABLE processed_events (
    consumer VARCHAR(255) NOT NULL,
    event_id VARCHAR(255) NOT NULL,
    processed_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (consumer, event_id)
);
```

```php
<?php

use CloudEvents\V1\CloudEventInterface;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpConsumer;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpPublisher;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpUrl;
use Tkotosz\CloudEventsOutbox\EventRecorder;
use Tkotosz\CloudEventsOutbox\Pdo\Deduplication;
use Tkotosz\CloudEventsOutbox\Pdo\OutboxRelay;
use Tkotosz\CloudEventsOutbox\Pdo\PdoOutbox;
use Tkotosz\CloudEventsOutbox\TraceContext;

$pdo = new PDO(/* the application's database */);
$recorder = new EventRecorder(new PdoOutbox($pdo), 'shop', [new TraceContext()]);

// a change and its event, in one transaction
$pdo->beginTransaction();
// … the change …
$recorder->record('shop.order.placed', $orderId, ['id' => $orderId]);
$pdo->commit();

// the worker, in a loop
$channel = AmqpUrl::channel(getenv('MESSAGE_BROKER_URL')); // amqp://user:password@host:5672/%2f
$relay = new OutboxRelay($pdo, new AmqpPublisher($channel)); // to the `events` topic exchange
$consumer = new AmqpConsumer($channel, 'shop', ['payments.payment.*']); // its queue and patterns
$consumer->setUp();
$once = new Deduplication($pdo);

$relay->relay(100); // up to 100 stored events
$consumer->receive(static function (CloudEventInterface $event) use ($once): void {
    $once->once('shop', $event, static function (CloudEventInterface $event): void {
        // … the work, through the same $pdo …
    });
}, 100); // up to 100 waiting events
```

- **`PdoOutbox`** inserts the event (its CloudEvents JSON) into the table, and throws
  `RecordedOutsideTransaction` when no transaction is open on the connection.
- **`OutboxRelay::relay($limit)`** sends the stored events, oldest first, through a `Publisher`,
  and deletes each one the publisher took; one it refuses stays stored, with the ones after
  it, for the next run. `pending()` counts what waits: a gauge for the metrics (an outbox that
  does not drain means the relay or the broker is down).
- **`AmqpPublisher`** declares the topic exchange (durable) before its first message and
  publishes plain CloudEvents JSON: routing key the event's type, persistent, `message_id` the
  event's id, content type `application/cloudevents+json`, `traceparent` and `tracestate` in the
  headers.
- **`AmqpConsumer`** declares its durable queue, binds the patterns, and `receive($handler,
  $max)` hands each waiting event to the handler, acknowledging it once the handler returns. A
  handler that throws puts the message back for a later round, and its exception goes on; a
  message that is no CloudEvent is dropped and said with an `UnexpectedValueException`.
  `receive()` returns when the queue is empty, so a worker does other work between rounds.
- **`Deduplication::once($consumer, $event, $work)`**: delivery is at least once, so the event's
  id is recorded with the work in one transaction; a repeat does nothing and gives `false`.

## Development

```sh
composer install --ignore-platform-req=ext-amqp   # without the amqp extension; CI installs it
vendor/bin/phpunit                 # the tests, and the README's usage example
# the AMQP adapter's tests need a RabbitMQ (CI runs one); without AMQP_TEST_URL they are skipped:
# AMQP_TEST_URL='amqp://guest:guest@localhost:5672/%2f' vendor/bin/phpunit
vendor/bin/phpstan analyse         # level max
vendor/bin/phpcs                   # code style (PSR-12, classes imported with use); vendor/bin/phpcbf fixes it
```

## License

MIT
