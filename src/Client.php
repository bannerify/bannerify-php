<?php

declare(strict_types=1);

namespace Bannerify;

use Bannerify\Generated\Operations;
use Bannerify\Types\Modification;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;

/**
 * Bannerify API Client
 * 
 * A simple, developer-friendly client for the Bannerify API.
 * Generate images and PDFs from templates at scale. The trait has the methods that
 * come from the API spec.
 */
class Client
{
    use Operations;

    public const VERSION = '0.7.0';

    private const SUPPORTED_FORMATS = ['png', 'jpeg', 'webp'];

    /** The waits in seconds before each new read of a video whose stream dropped. */
    private const RECONNECT_DELAYS = [1, 2, 4, 8];

    private HttpClient $httpClient;
    private string $apiKey;
    private string $baseUrl;

    /**
     * Create a new Bannerify client
     * 
     * @param string $apiKey Your Bannerify API key
     * @param array $options Optional configuration (baseUrl, timeout)
     */
    public function __construct(string $apiKey, array $options = [])
    {
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($options['baseUrl'] ?? 'https://api.bannerify.co/v1', '/');

        $this->httpClient = new HttpClient([
            // Trailing slash required so relative paths resolve under /v1/
            'base_uri' => $this->baseUrl . '/',
            'timeout' => $options['timeout'] ?? 60.0,
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'User-Agent' => 'bannerify-php/' . self::VERSION,
            ],
        ]);
    }

    /**
     * Render a video template as an MP4 and stream the events of the render.
     * Each second of the video counts as one generation, and as two at 60 fps. When
     * the stream drops, the client reads the same video again by its id, so the video does not render twice.
     *
     * @param string $templateId Template ID
     * @param array $options Options including modifications
     * @return \Generator<int, array> Events: ['type' => 'created', 'id', 'warnings'] with the id of
     *   the video and what the render does not use of the modifications, ['type' => 'queued', 'ahead'] while the video waits for a renderer,
     *   ['type' => 'progress', 'frame', 'totalFrames', 'progress'] while its frames render,
     *   then ['type' => 'done', 'url'] or ['type' => 'error', 'error']
     */
    public function renderVideo(string $templateId, array $options = []): \Generator
    {
        yield from $this->followVideo(null, [
            'apiKey' => $this->apiKey,
            'templateId' => $templateId,
            'modifications' => Wire::encode($options['modifications'] ?? [], ['each' => Modification::SHAPE]),
        ]);
    }

    /**
     * Start the render of a video template and answer its id at once. The client does not
     * send this request again, because a second request renders a second video. Read the
     * video later with getVideo or watchVideo.
     *
     * @param string $templateId Template ID
     * @param array $modifications Values by layer name, or a list of modifications
     * @return array{result?: array, error?: array} Response with the video ('id' and
     *   'status' => 'queued') or error
     */
    public function createVideo(string $templateId, array $modifications = []): array
    {
        return $this->send('POST', 'templates/renderVideo', ['wait' => 'false'], [
            'apiKey' => $this->apiKey,
            'templateId' => $templateId,
            'modifications' => Wire::encode($modifications, ['each' => Modification::SHAPE]),
        ], $this->decode(...), 202);
    }

    /**
     * Stream the events of a video again, from its latest one, as renderVideo does
     *
     * @param string $id Video ID (e.g., 'vid_xxx'), from the 'created' event of renderVideo
     * @return \Generator<int, array> The events of renderVideo, without 'created'
     */
    public function watchVideo(string $id): \Generator
    {
        yield from $this->followVideo($id, null);
    }

    /**
     * The events of a video until 'done' or 'error'. The first request sends the render
     * when there is one, else it reads the video $videoId. When the stream drops, the
     * client waits and reads the video again by its id (from 'created'). It never sends
     * the render again, because that renders and bills a second video. A refused render
     * is the last event, and so is a refused read, except a server error, which is tried
     * again.
     *
     * @return \Generator<int, array>
     */
    private function followVideo(?string $videoId, ?array $render): \Generator
    {
        foreach ([...self::RECONNECT_DELAYS, null] as $delay) {
            try {
                $response = $this->openVideoEvents($videoId, $render);
                $status = $response->getStatusCode();
                if ($status !== 200 && ($status < 500 || $render !== null)) {
                    yield ['type' => 'error', ...$this->parseErrorResponse($response)];
                    return;
                }

                if ($status === 200) {
                    foreach ($this->readEvents($response->getBody()) as $event) {
                        if ($event['type'] === 'created') {
                            $videoId = $event['id'];
                        }
                        yield $event;
                        if ($event['type'] === 'done' || $event['type'] === 'error') {
                            return;
                        }
                    }
                }
            } catch (\RuntimeException) {
                // A Guzzle transfer error or a failed read: the connection dropped.
            }

            if ($videoId === null || $delay === null) {
                yield ['type' => 'error', ...$this->buildError('TIMEOUT_ERROR', $videoId === null
                    ? 'Lost the connection before the video got an id.'
                    : "Lost the connection to the video $videoId. Read it again with getVideo.")];
                return;
            }
            sleep($delay);
            $render = null;
        }
    }

    /**
     * Open the event stream of a new render, or of the video $videoId
     */
    private function openVideoEvents(?string $videoId, ?array $render): \Psr\Http\Message\ResponseInterface
    {
        $options = [
            'headers' => ['Accept' => 'text/event-stream'],
            'http_errors' => false,
            'stream' => true,
            // A render can wait in line for minutes, so only the connection has a timeout.
            'timeout' => 0,
            'connect_timeout' => $this->httpClient->getConfig('timeout'),
        ];

        if ($render !== null) {
            return $this->httpClient->post('templates/renderVideo', [
                ...$options,
                'query' => ['stream' => 'true'],
                'json' => $render,
            ]);
        }

        return $this->httpClient->get('videos/' . rawurlencode((string) $videoId), [
            ...$options,
            'query' => ['apiKey' => $this->apiKey, 'stream' => 'true'],
        ]);
    }

    /**
     * The JSON of each 'data' field of a server-sent event stream
     *
     * @return \Generator<int, array>
     */
    private function readEvents(\Psr\Http\Message\StreamInterface $body): \Generator
    {
        $data = [];
        while (!$body->eof()) {
            $line = rtrim(Utils::readLine($body), "\r\n");
            if (str_starts_with($line, 'data:')) {
                $data[] = trim(substr($line, 5));
            } elseif ($line === '' && $data !== []) {
                yield json_decode(implode("\n", $data), true, 512, JSON_THROW_ON_ERROR);
                $data = [];
            }
        }
    }

    /**
     * Render a video template as an MP4 and wait until it is stored
     *
     * @param string $templateId Template ID
     * @param array $options Options including modifications
     * @return array{result?: string, error?: array} Response with the URL of the MP4 or error
     */
    public function renderAndWaitVideo(string $templateId, array $options = []): array
    {
        $warnings = [];
        foreach ($this->renderVideo($templateId, $options) as $event) {
            if ($event['type'] === 'created') {
                $warnings = $event['warnings'] ?? [];
            }
            if ($event['type'] === 'done') {
                return ['result' => $event['url'], ...($warnings === [] ? [] : ['warnings' => $warnings])];
            }
            if ($event['type'] === 'error') {
                return ['error' => $event['error']];
            }
        }

        return $this->buildError('STREAM_ENDED', 'The render ended before the video was done');
    }

    /**
     * Generate a signed URL for on-demand image generation
     * 
     * @param string $templateId Template ID
     * @param array $options Options including modifications, format ('png','jpeg','webp'), quality (1-100, for jpeg and webp), frame (of a video template, from 0), nocache
     * @return string The signed URL
     */
    public function generateImageSignedUrl(string $templateId, array $options = []): string
    {
        $params = [];

        if (isset($options['format'])) {
            $format = $this->normalizeFormat($options['format']);
            if ($format === null) {
                throw new InvalidArgumentException('format must be one of: png, jpeg, webp');
            }
            $params['format'] = $format;
        }

        if (isset($options['modifications'])) {
            $params['modifications'] = json_encode($options['modifications']);
        }

        foreach (['quality', 'frame'] as $name) {
            if (isset($options[$name])) {
                $params[$name] = (string) $options[$name];
            }
        }

        if (isset($options['nocache']) && $options['nocache']) {
            $params['nocache'] = 'true';
        }

        return $this->signedUrl($templateId, $params);
    }

    /**
     * Generate a signed URL of a video template, without a request. With 'm3u8' (the default) it is
     * the video link, an HLS playlist that starts to play while the video renders. With 'mp4' it
     * redirects to the MP4 once it rendered, for videos of up to 15 seconds.
     *
     * @param string $templateId Template ID of a video template
     * @param array $options Options including modifications, format ('m3u8','mp4'), nocache
     * @return string The signed URL
     */
    public function generateVideoSignedUrl(string $templateId, array $options = []): string
    {
        $params = [];

        if (isset($options['format'])) {
            $format = strtolower((string) $options['format']);
            if (!in_array($format, ['m3u8', 'mp4'], true)) {
                throw new InvalidArgumentException('format must be one of: m3u8, mp4');
            }
            $params['format'] = $format;
        }

        if (isset($options['modifications'])) {
            $params['modifications'] = json_encode($options['modifications']);
        }

        if (isset($options['nocache']) && $options['nocache']) {
            $params['nocache'] = 'true';
        }

        return $this->signedUrl($templateId, $params);
    }

    /**
     * The URL of /templates/signedurl with the parameters, signed with the API key.
     *
     * @param array<string, string> $params
     */
    private function signedUrl(string $templateId, array $params): string
    {
        $params['apiKeyHashed'] = hash('sha256', $this->apiKey);
        $params['templateId'] = $templateId;
        ksort($params);

        // HMAC keyed with the API key, so the URL can be shared without
        // exposing anything that can sign a different one.
        $queryString = $this->encodeQuery($params);
        $sign = hash_hmac('sha256', $queryString, $this->apiKey);

        return $this->baseUrl . '/templates/signedurl?' . $queryString . '&sign=' . $sign;
    }

    /**
     * Encode the parameters like JavaScript's URLSearchParams, which is how the
     * server rebuilds the text that it verifies. http_build_query encodes "*" as
     * %2A, so it is put back.
     *
     * @param array<string, string> $params
     */
    private function encodeQuery(array $params): string
    {
        return str_replace('%2A', '*', http_build_query($params, '', '&', PHP_QUERY_RFC1738));
    }

    /**
     * Every request with one answer, the generated ones included.
     *
     * @param array<string, bool|int|float|string> $query
     * @param array<string, mixed>|null $body Sent as JSON
     * @param (\Closure(string): mixed)|null $read Makes `result` from the body; without it, the body
     * @return array{result?: mixed, warnings?: list<array<string, string>>, error?: array<string, mixed>}
     */
    private function send(
        string $method,
        string $path,
        array $query,
        ?array $body,
        ?\Closure $read = null,
        int $expectedStatus = 200,
    ): array {
        try {
            $options = ['http_errors' => false];
            if ($query !== []) {
                // http_build_query writes true as 1, and the API reads "true".
                $options['query'] = array_map(
                    static fn (mixed $value): mixed => is_bool($value) ? var_export($value, true) : $value,
                    $query,
                );
            }
            if ($body !== null) {
                $options['json'] = $body;
            }

            $response = $this->httpClient->request($method, $path, $options);
            if ($response->getStatusCode() !== $expectedStatus) {
                return $this->parseErrorResponse($response);
            }

            $content = $response->getBody()->getContents();

            $result = ['result' => $read === null ? $content : $read($content)];
            $warnings = $response->getHeaderLine('Bannerify-Warnings');

            return $warnings === '' ? $result : [...$result, 'warnings' => $this->decode($warnings)];
        } catch (GuzzleException $e) {
            // Guzzle puts the URL in its messages, and the query holds the API key.
            $message = str_replace(rawurlencode($this->apiKey), '***', $e->getMessage());

            return $this->buildError('REQUEST_ERROR', $message);
        } catch (\Throwable $e) {
            return $this->buildError('EXCEPTION', $e->getMessage());
        }
    }

    private function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{error: array}
     */
    private function parseErrorResponse(\Psr\Http\Message\ResponseInterface $response): array
    {
        $body = $response->getBody()->getContents();
        $contentType = $response->getHeaderLine('Content-Type');

        if ($body !== '' && str_contains($contentType, 'application/json')) {
            $data = json_decode($body, true);
            if (is_array($data) && isset($data['error']) && is_array($data['error'])) {
                return ['error' => $data['error']];
            }
        }

        return $this->buildError('HTTP_ERROR', 'HTTP ' . $response->getStatusCode());
    }

    /**
     * Build an error response
     * 
     * @param string $code Error code
     * @param string $message Error message
     * @return array Error response
     */
    private function buildError(string $code, string $message): array
    {
        return [
            'error' => [
                'code' => $code,
                'message' => $message,
                'docs' => 'https://bannerify.co/docs',
            ],
        ];
    }

    private function normalizeFormat(?string $format): ?string
    {
        $value = $format ?? 'png';
        if (!in_array($value, self::SUPPORTED_FORMATS, true)) {
            return null;
        }
        return $value;
    }
}
