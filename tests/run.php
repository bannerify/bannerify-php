<?php

declare(strict_types=1);

// Run with: composer test

require __DIR__ . '/../vendor/autoload.php';

use Bannerify\Client;
use Bannerify\Types\Modification;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

// The vectors come from the JavaScript URLSearchParams, which the server uses to
// verify a signed URL.
$vectors = json_decode(
    file_get_contents(__DIR__ . '/../testdata/signed-url-vectors.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);

$failures = 0;

$check = function (string $name, callable $test) use (&$failures): void {
    try {
        $test();
        echo "✓ $name\n";
    } catch (Throwable $e) {
        $failures++;
        echo "✗ $name\n    " . str_replace("\n", "\n    ", $e->getMessage()) . "\n";
    }
};

$assertSame = function (mixed $expected, mixed $actual, string $label = '') {
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($label !== '' ? "$label\n" : '')
            . 'expected: ' . var_export($expected, true) . "\nactual:   " . var_export($actual, true),
        );
    }
};

$queryPair = function (string $url, string $key): ?string {
    foreach (explode('&', explode('?', $url, 2)[1]) as $pair) {
        if (str_starts_with($pair, "$key=")) {
            return $pair;
        }
    }

    return null;
};

/** A client whose HTTP calls get the $responses in turn and are recorded in $history. */
$mockedClient = function (array &$history, Response ...$responses) use ($vectors): Client {
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    $client = new Client($vectors['apiKey'], ['baseUrl' => $vectors['baseUrl']]);
    (new ReflectionProperty(Client::class, 'httpClient'))->setValue(
        $client,
        new HttpClient(['handler' => $stack, 'base_uri' => $vectors['baseUrl'] . '/']),
    );

    return $client;
};

$check('takes values by layer name and answers the warnings', function () use ($mockedClient, $assertSame) {
    $history = [];
    $warnings = [['code' => 'LAYER_NOT_FOUND', 'name' => 'titel', 'message' => 'No layer']];
    $client = $mockedClient($history, new Response(200, ['Bannerify-Warnings' => json_encode($warnings)], 'image'));
    $modifications = ['titel' => 'Sale', 'badge' => ['text' => 'New']];

    $result = $client->createImage('tpl_x', ['modifications' => $modifications]);

    $assertSame(['result' => 'image', 'warnings' => $warnings], $result);
    $body = json_decode((string) $history[0]['request']->getBody(), true);
    $assertSame($modifications, $body['modifications']);
});

$signer = new Client($vectors['apiKey'], ['baseUrl' => $vectors['baseUrl']]);

foreach ($vectors['encoded'] as $vector) {
    $check('encodes ' . json_encode($vector['input']) . ' like URLSearchParams', function () use ($signer, $vector, $queryPair, $assertSame) {
        $url = $signer->generateImageSignedUrl($vector['input']);

        $assertSame('templateId=' . $vector['encoded'], $queryPair($url, 'templateId'));
    });
}

foreach ($vectors['golden'] as $golden) {
    $check('builds the golden URL: ' . $golden['name'], function () use ($signer, $golden, $assertSame) {
        $names = ['format', 'modifications', 'quality', 'frame', 'nocache'];
        $options = array_intersect_key($golden, array_flip($names));

        $assertSame($golden['url'], $signer->generateImageSignedUrl($golden['templateId'], $options));
    });
}

foreach ($vectors['videoGolden'] as $golden) {
    $check('builds the golden video URL: ' . $golden['name'], function () use ($signer, $golden, $assertSame) {
        $options = ['nocache' => $golden['nocache']];
        if ($golden['format'] !== null) {
            $options['format'] = $golden['format'];
        }
        if ($golden['modifications'] !== null) {
            $options['modifications'] = $golden['modifications'];
        }

        $assertSame($golden['url'], $signer->generateVideoSignedUrl($golden['templateId'], $options));
    });
}

$check('signs the sorted query', function () use ($signer, $vectors, $assertSame) {
    $url = $signer->generateImageSignedUrl('tpl_x', [
        'format' => 'jpeg',
        'modifications' => [['name' => 'title', 'text' => 'A*B~C']],
    ]);

    $pairs = explode('&', explode('?', $url, 2)[1]);
    $sign = array_pop($pairs);
    $sorted = $pairs;
    sort($sorted);

    $assertSame($sorted, $pairs, 'parameters are not sorted by name');
    $assertSame('sign=' . hash_hmac('sha256', implode('&', $pairs), $vectors['apiKey']), $sign);
});

$check('rejects an unsupported format for a signed URL', function () use ($signer) {
    try {
        $signer->generateImageSignedUrl('tpl_x', ['format' => 'gif']);
    } catch (InvalidArgumentException $e) {
        return;
    }

    throw new RuntimeException('expected an InvalidArgumentException');
});

$check('createImage sends no thumbnail field', function () use ($mockedClient, $assertSame) {
    $history = [];
    $client = $mockedClient($history, new Response(200, [], 'image'));

    $result = $client->createImage('tpl_x', ['thumbnail' => true]);

    $assertSame(['result' => 'image'], $result);
    $body = json_decode((string) $history[0]['request']->getBody(), true);
    $keys = array_keys($body);
    sort($keys);
    $assertSame(['apiKey', 'format', 'modifications', 'templateId'], $keys);
});

$check('createStoredImage sends no thumbnail field', function () use ($mockedClient, $assertSame) {
    $history = [];
    $client = $mockedClient($history, new Response(200, [], '{"url":"https://images.bannerify.co/files/a.png"}'));

    $result = $client->createStoredImage('tpl_x', ['thumbnail' => true]);

    $assertSame(['result' => 'https://images.bannerify.co/files/a.png'], $result);
    $body = json_decode((string) $history[0]['request']->getBody(), true);
    $keys = array_keys($body);
    sort($keys);
    $assertSame(['apiKey', 'format', 'modifications', 'templateId'], $keys);
});

$check('Modification objects leave out null fields in a request', function () use ($mockedClient, $assertSame) {
    $history = [];
    $client = $mockedClient($history, new Response(200, [], 'image'));

    $client->createImage('tpl_x', [
        'modifications' => [
            new Modification(name: 'title', text: 'Hello'),
            new Modification(name: 'photo', src: 'https://example.com/a.png', visible: false),
        ],
    ]);

    $body = json_decode((string) $history[0]['request']->getBody(), true);
    $assertSame(
        [
            ['name' => 'title', 'text' => 'Hello'],
            ['name' => 'photo', 'src' => 'https://example.com/a.png', 'visible' => false],
        ],
        $body['modifications'],
    );
});

$check('Modification objects leave out null fields in a signed URL', function () use ($signer, $queryPair, $assertSame) {
    $url = $signer->generateImageSignedUrl('tpl_x', [
        'modifications' => [new Modification(name: 'title', text: 'Hello')],
    ]);

    parse_str((string) $queryPair($url, 'modifications'), $query);
    $assertSame('[{"name":"title","text":"Hello"}]', $query['modifications']);
});

$check('returns the API error object', function () use ($mockedClient, $assertSame) {
    $history = [];
    $error = [
        'code' => 'BAD_REQUEST',
        'message' => 'Invalid api key',
        'docs' => 'https://bannerify.co/docs/api-reference/errors/code/BAD_REQUEST',
        'requestId' => 'req:abc123',
    ];
    $client = $mockedClient($history, new Response(400, ['Content-Type' => 'application/json'], json_encode(['error' => $error])));

    $assertSame(['error' => $error], $client->createImage('tpl_x'));
});

$sse = fn (array $events): Response => new Response(
    200,
    ['Content-Type' => 'text/event-stream'],
    implode('', array_map(fn (array $event) => "event: {$event['type']}\ndata: " . json_encode($event) . "\n\n", $events)),
);
$done = ['type' => 'done', 'url' => 'https://images.bannerify.co/files/a.mp4'];

$check('renderVideo streams the events of the render', function () use ($mockedClient, $assertSame, $sse, $done, $vectors) {
    $history = [];
    $client = $mockedClient($history, $sse([
        ['type' => 'queued', 'ahead' => 1],
        ['type' => 'progress', 'frame' => 30, 'totalFrames' => 60, 'progress' => 0.5],
        $done,
    ]));

    $events = iterator_to_array($client->renderVideo('tpl_x', [
        'modifications' => [new Modification(name: 'Title', text: 'Hi')],
    ]), false);

    $assertSame(['queued', 'progress', 'done'], array_column($events, 'type'));
    $request = $history[0]['request'];
    $assertSame('/v1/templates/renderVideo', $request->getUri()->getPath());
    $assertSame('stream=true', $request->getUri()->getQuery());
    $assertSame(
        ['apiKey' => $vectors['apiKey'], 'templateId' => 'tpl_x', 'modifications' => [['name' => 'Title', 'text' => 'Hi']]],
        json_decode((string) $request->getBody(), true),
    );
});

$check('renderVideo turns a refused request into one error event', function () use ($mockedClient, $assertSame) {
    $history = [];
    $error = [
        'code' => 'PRECONDITION_FAILED',
        'message' => 'Video rendering is not available yet.',
        'docs' => '',
        'requestId' => 'req_1',
    ];
    $client = $mockedClient($history, new Response(412, ['Content-Type' => 'application/json'], json_encode(['error' => $error])));

    $assertSame([['type' => 'error', 'error' => $error]], iterator_to_array($client->renderVideo('tpl_x'), false));
});

$check('renderVideo reads the same video again by its id when the stream drops', function () use ($mockedClient, $assertSame, $sse, $done, $vectors) {
    $history = [];
    $client = $mockedClient(
        $history,
        // The stream ends before 'done', like a lost connection.
        $sse([['type' => 'created', 'id' => 'vid_1'], ['type' => 'queued', 'ahead' => 0]]),
        $sse([['type' => 'progress', 'frame' => 60, 'totalFrames' => 60, 'progress' => 1], $done]),
    );

    $events = iterator_to_array($client->renderVideo('tpl_x'), false);

    $assertSame(['created', 'queued', 'progress', 'done'], array_column($events, 'type'));
    $assertSame(
        ['POST /v1/templates/renderVideo', 'GET /v1/videos/vid_1'],
        array_map(fn (array $call) => $call['request']->getMethod() . ' ' . $call['request']->getUri()->getPath(), $history),
    );
    parse_str($history[1]['request']->getUri()->getQuery(), $query);
    $assertSame(['apiKey' => $vectors['apiKey'], 'stream' => 'true'], $query);
});

$check('renderVideo does not send the render again when it fails before the video has an id', function () use ($mockedClient, $assertSame) {
    $history = [];
    $error = ['code' => 'INTERNAL_SERVER_ERROR', 'message' => 'Refused.', 'docs' => '', 'requestId' => 'r'];
    $client = $mockedClient($history, new Response(500, ['Content-Type' => 'application/json'], json_encode(['error' => $error])));

    $assertSame([['type' => 'error', 'error' => $error]], iterator_to_array($client->renderVideo('tpl_x'), false));
    $assertSame(1, count($history));
});

$check('getVideo answers the status and the URL of a video', function () use ($mockedClient, $assertSame, $done, $vectors) {
    $history = [];
    $video = ['id' => 'vid_1', 'status' => 'done', 'url' => $done['url']];
    $client = $mockedClient($history, new Response(200, ['Content-Type' => 'application/json'], json_encode($video)));

    $assertSame(['result' => $video], $client->getVideo('vid_1'));
    $assertSame('/v1/videos/vid_1', $history[0]['request']->getUri()->getPath());
    $assertSame('apiKey=' . urlencode($vectors['apiKey']), $history[0]['request']->getUri()->getQuery());
});

$check('createVideo answers the id of the video at once', function () use ($mockedClient, $assertSame) {
    $history = [];
    $created = ['id' => 'vid_1', 'status' => 'queued'];
    $client = $mockedClient($history, new Response(202, ['Content-Type' => 'application/json'], json_encode($created)));

    $assertSame(['result' => $created], $client->createVideo('tpl_x', [['name' => 'title', 'text' => 'Hi']]));
    $assertSame(1, count($history));
    $request = $history[0]['request'];
    $assertSame('POST', $request->getMethod());
    $assertSame('/v1/templates/renderVideo', $request->getUri()->getPath());
    $assertSame('wait=false', $request->getUri()->getQuery());
    $body = json_decode((string) $request->getBody(), true);
    $assertSame('tpl_x', $body['templateId']);
    $assertSame([['name' => 'title', 'text' => 'Hi']], $body['modifications']);
});

$check('renderAndWaitVideo answers the URL of the video, or the error', function () use ($mockedClient, $assertSame, $sse, $done) {
    $history = [];
    $waited = $mockedClient($history, $sse([['type' => 'queued', 'ahead' => 0], $done]));
    $assertSame(['result' => $done['url']], $waited->renderAndWaitVideo('tpl_x'));

    $error = ['code' => 'INTERNAL_SERVER_ERROR', 'message' => 'Could not download a clip.', 'requestId' => 'req_2'];
    $failed = $mockedClient($history, $sse([['type' => 'error', 'error' => $error]]));
    $assertSame(['error' => $error], $failed->renderAndWaitVideo('tpl_x'));
});

// testdata/requests.json has, for each operation of the API, the request that the SDK must send.
$spec = json_decode(file_get_contents(__DIR__ . '/../testdata/requests.json'), false, 512, JSON_THROW_ON_ERROR);
$toArray = fn (mixed $value): mixed => json_decode(json_encode($value), true, 512, JSON_THROW_ON_ERROR);

/** JSON with sorted keys, which keeps {} and [] apart. */
$canonical = function (mixed $value) use (&$canonical): mixed {
    if ($value instanceof stdClass) {
        $sorted = (array) $value;
        ksort($sorted);

        return (object) array_map($canonical, $sorted);
    }

    return is_array($value) ? array_map($canonical, $value) : $value;
};
$json = fn (mixed $value): string => json_encode($canonical($value), JSON_THROW_ON_ERROR);

foreach ($spec->cases as $case) {
    $name = "sends the request of $case->operationId ($case->name)";
    $check($name, function () use ($case, $spec, $toArray, $json, $assertSame) {
        if (!method_exists(Client::class, $case->operationId)) {
            throw new RuntimeException("Client has no method $case->operationId. Run `bun run sdks:generate`.");
        }

        $history = [];
        $response = $case->response;
        $body = $response->contentType === 'application/json' ? json_encode($response->body) : $response->body;
        $stack = HandlerStack::create(new MockHandler([
            new Response($response->status, ['Content-Type' => $response->contentType], $body),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Client($spec->apiKey);
        (new ReflectionProperty(Client::class, 'httpClient'))->setValue(
            $client,
            new HttpClient(['handler' => $stack, 'base_uri' => 'https://api.bannerify.co/v1/']),
        );

        $arguments = $toArray($case->arguments);
        $options = $toArray($case->options);
        if ($options !== []) {
            $arguments['options'] = $options;
        }
        $result = $client->{$case->operationId}(...$arguments);

        $assertSame(null, $result['error'] ?? null, 'the method answered an error');
        $request = $history[0]['request'];
        $expected = $case->request;
        $assertSame($expected->method, $request->getMethod(), 'method');
        $assertSame($expected->path, $request->getUri()->getPath(), 'path');

        parse_str($request->getUri()->getQuery(), $query);
        $assertSame($json((object) $expected->query), $json((object) $query), 'query');

        $sent = (string) $request->getBody();
        if ($expected->body === null) {
            $assertSame('', $sent, 'body');
            return;
        }
        $sent = json_decode($sent, false, 512, JSON_THROW_ON_ERROR);
        // A field that the caller left out may be sent with its default.
        foreach ($expected->defaults as $field => $value) {
            if (property_exists($sent, $field) && !property_exists($expected->body, $field)) {
                $assertSame($json($value), $json($sent->$field), "default of $field");
                unset($sent->$field);
            }
        }
        $assertSame($json($expected->body), $json($sent), 'body');
    });
}

$check('Modification has the fields of the spec and no other', function () use ($spec, $assertSame) {
    $fields = array_map(
        fn (ReflectionParameter $parameter) => $parameter->getName(),
        (new ReflectionMethod(Modification::class, '__construct'))->getParameters(),
    );
    $expected = $spec->modificationFields;
    sort($fields);
    sort($expected);

    $assertSame($expected, $fields);
});

$check('sends an empty object as {} and an empty list as []', function () use ($mockedClient, $assertSame) {
    $history = [];
    $client = $mockedClient($history, new Response(200, [], 'image'));

    $client->createImage('tpl_x', ['modifications' => [
        new Modification(name: 'a', values: [], rows: []),
        ['name' => 'b', 'values' => [], 'rows' => [[]]],
    ]]);

    $assertSame(
        '[{"name":"a","rows":[],"values":{}},{"name":"b","values":{},"rows":[{}]}]',
        json_encode(json_decode((string) $history[0]['request']->getBody())->modifications),
    );
});

$check('refuses an unsupported format without a request', function () use ($mockedClient, $assertSame) {
    $history = [];
    $client = $mockedClient($history);

    foreach (['createImage', 'createStoredImage'] as $method) {
        $assertSame('INVALID_FORMAT', $client->$method('tpl_x', ['format' => 'gif'])['error']['code']);
    }
    $assertSame([], $history);
});

$check('a network error does not show the API key', function () use ($assertSame) {
    $client = new Client('secret key', ['baseUrl' => 'http://127.0.0.1:1']);
    $error = $client->getVideo('vid_x')['error'];

    $assertSame('REQUEST_ERROR', $error['code']);
    $assertSame(0, preg_match('/secret/', $error['message']), $error['message']);
});

echo $failures === 0 ? "\nAll tests passed\n" : "\n$failures test(s) failed\n";
exit($failures === 0 ? 0 : 1);
