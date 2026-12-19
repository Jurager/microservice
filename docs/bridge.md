---
title: Binary responses
weight: 25
---

By default, services exchange responses in JSON. The [bridge](https://github.com/Jurager/bridge) extension allows services to exchange binary frames instead, reducing network traffic and the time spent encoding and decoding responses.

No changes to your application code are required.

## Installation

To get started, add the following instruction to each service's Dockerfile:

```dockerfile
COPY --from=ghcr.io/jurager/bridge:1-php8.5-alpine / /
```

Once installed, the extension is enabled automatically. Services without the extension continue to communicate over JSON, allowing you to roll it out gradually.

## How it works

When making a request, the client indicates that it accepts binary frames.

If the receiving service supports them, it returns a binary frame for both successful and error responses.

Clients that do not accept binary frames, including browsers, continue to receive JSON.

Only response bodies are exchanged as binary frames. Request bodies and events remain in JSON.

### Reading responses

You may continue to use `json()`, `models()`, and all other methods for [reading responses](responses.md) as usual.

When calling `body()` or `passthrough()`, the extension converts the frame directly to JSON, preserving the original content type.

The [gateway](gateway.md) uses this behavior to return JSON responses to its clients.

### JSON responses

The extension also handles JSON encoding for responses created using `response()->json()` and Laravel's API resources. Unicode characters and slashes remain unescaped.

Responses with custom JSON encoding options are handled by PHP.

## Using bridge outside Laravel

The bridge protocol is independent of Laravel. Services that do not use this package may also exchange binary frames by implementing the [HTTP protocol](https://github.com/Jurager/bridge#exchanging-frames-over-http).

## Disabling bridge

To disable the extension for a particular service, set the `SERVICE_BRIDGE` environment variable to `false` in your `.env` file:

```ini
SERVICE_BRIDGE=false
```

The service will use PHP's native JSON encoding, even if the extension is installed.