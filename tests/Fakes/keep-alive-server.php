<?php

declare(strict_types=1);

// Answers with the number of the connection asked over; /break drops it without an answer,
// /cut/<status> drops it mid-body, /log lists what was asked.
$server = stream_socket_server('tcp://127.0.0.1:0');
$clients = $numbers = $log = [];
$accepted = 0;

echo stream_socket_get_name($server, false), PHP_EOL;

while (true) {
    $ready = [$server, ...$clients];
    $write = $except = null;

    if (! stream_select($ready, $write, $except, 30)) {
        exit;
    }

    foreach ($ready as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server);
            $clients[(int) $client] = $client;
            $numbers[(int) $client] = ++$accepted;

            continue;
        }

        $request = (string) fread($socket, 65536);
        [$method, $path] = [...explode(' ', $request, 3), '', ''];

        if ($path !== '/log' && $request !== '') {
            $log[] = "{$method} {$path}";
        }

        if (preg_match('#^/cut/(\d{3})#', $path, $cut)) {
            fwrite($socket, "HTTP/1.1 {$cut[1]} Cut\r\nContent-Type: application/json\r\nContent-Length: 500\r\n\r\n{\"data\":[");
        }

        if ($request === '' || $path === '/break' || $cut) {
            unset($clients[(int) $socket]);
            fclose($socket);

            continue;
        }

        $body = json_encode($path === '/log' ? $log : ['connection' => $numbers[(int) $socket]]);
        $length = strlen($body);

        fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {$length}\r\n\r\n{$body}");
    }
}
