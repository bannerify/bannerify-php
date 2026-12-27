# Bannerify PHP SDK

Official PHP SDK for [Bannerify](https://bannerify.co) - Generate images and PDFs at scale via API.

[![License](https://img.shields.io/badge/License-MIT-blue.svg)](https://opensource.org/licenses/MIT)
[![PHP Version](https://img.shields.io/badge/php-%3E%3D8.1-8892BF.svg)](https://php.net)

## Installation

Install via Composer:

```bash
composer require bannerify/bannerify
```

## Quick Start

```php
<?php

require 'vendor/autoload.php';

use Bannerify\Client;

// Create client with your API key
$client = new Client('your-api-key');

// Generate an image
$result = $client->createImage('tpl_xxxxxxxxx', [
    'modifications' => [
        'title' => 'Hello World',
        'subtitle' => 'From PHP SDK'
    ]
]);

if (isset($result['result'])) {
    file_put_contents('output.png', $result['result']);
    echo "Image created successfully!";
} else {
    echo "Error: " . $result['error']['message'];
}
```

Each key of `modifications` is a layer name, and its value is the text, image URL or other main value of the layer. Pass an array such as `['title' => ['text' => 'Sale', 'color' => '#e11d48']]` to set several fields, or a list of modifications with a `name`.

A render also has `warnings` when it does not use a part of the modifications, for example a layer name that the template does not have.

## Features

- 🚀 Simple, intuitive API
- 🔒 PHPDoc array shapes for PHPStan
- ⚡ Built on Guzzle for reliability
- 🎯 Result/Error pattern for explicit error handling
- 📝 Comprehensive documentation
- ✅ Well-tested

## Usage

### Creating Images

```php
// Generate PNG
$result = $client->createImage('tpl_xxxxxxxxx', [
    'modifications' => [
        'title' => 'My Title',
        'image' => 'https://example.com/image.jpg'
    ]
]);

// Generate WebP
$result = $client->createImage('tpl_xxxxxxxxx', [
    'format' => 'webp',
    'modifications' => [
        'title' => 'My Title'
    ]
]);
```

A modification can also be a `Bannerify\Types\Modification` object. The SDK leaves out every field that is `null`:

```php
use Bannerify\Types\Modification;

$result = $client->createImage('tpl_xxxxxxxxx', [
    'modifications' => [
        new Modification(name: 'title', text: 'My Title'),
        new Modification(name: 'image', src: 'https://example.com/image.jpg'),
    ]
]);
```

### Creating PDFs

```php
$result = $client->createPdf('tpl_xxxxxxxxx', [
    'modifications' => [
        'title' => 'Invoice #123'
    ]
]);

if (isset($result['result'])) {
    file_put_contents('invoice.pdf', $result['result']);
}
```

### Storing Files

`createStoredImage` and `createStoredPdf` save the file and return its URL. With `s3Config` the file goes to your own S3-compatible bucket, which needs the Scale or Enterprise plan.

```php
$result = $client->createStoredImage('tpl_xxxxxxxxx', [
    'format' => 'jpeg',
    'quality' => 80,
    's3Config' => [
        'endPoint' => 's3.amazonaws.com',
        'region' => 'us-east-1',
        'bucket' => 'my-images',
        'accessKey' => getenv('S3_ACCESS_KEY'),
        'secretKey' => getenv('S3_SECRET_KEY'),
    ],
]);

echo $result['result'] ?? $result['error']['message'];
```

### Reading Templates

```php
$workspace = $client->getInfo();
$templates = $client->listTemplates(['includeLayers' => true]);
$template = $client->getTemplate('tpl_xxxxxxxxx');
```

### Generating Signed URLs

```php
$signedUrl = $client->generateImageSignedUrl('tpl_xxxxxxxxx', [
    'modifications' => [
        'title' => 'Dynamic Title'
    ],
    'format' => 'png'
]);

// Use in HTML
echo "<img src='{$signedUrl}' alt='Generated Image' />";
```

### Rendering Videos

A video template renders as an MP4. Each second of the video counts as one generation, and as two at 60 fps.

```php
// Follow the render: created, queued, progress, then done or error
foreach ($client->renderVideo('tpl_xxxxxxxxx', ['modifications' => ['title' => 'Hi']]) as $event) {
    match ($event['type']) {
        'progress' => printf("%d%%\n", $event['progress'] * 100),
        'done' => print($event['url'] . "\n"),
        'error' => print($event['error']['message'] . "\n"),
        default => null,
    };
}

// Or wait for the URL of the MP4
$result = $client->renderAndWaitVideo('tpl_xxxxxxxxx');
```

The `created` event gives the id of the video. The video renders to its end even when the connection drops. Then `renderVideo` reads the same video again by its id: it waits 1, 2, 4 and 8 seconds before each of 4 attempts, and it never sends the render again. When the attempts run out, the last event is an `error` with the code `TIMEOUT_ERROR`.

```php
// Start the video and get its id at once, without waiting
$created = $client->createVideo('tpl_xxxxxxxxx'); // ['result' => ['id', 'status' => 'queued']] or ['error' => [...]]
```

`createVideo` sends the render once and never again, because a second request renders a second video.

```php
// Read the video later by its id
$video = $client->getVideo('vid_xxx'); // ['result' => ['id', 'status', 'url']] or ['error' => [...]]

// Follow its events again, from the latest one
foreach ($client->watchVideo('vid_xxx') as $event) {
    echo $event['type'] . "\n";
}
```

### Video Links

A signed URL of a video template plays the video without a request from your server. The video link (`m3u8`, the default) is an HLS playlist: it starts to play while the video renders, and plays at once when the same video rendered before. An edit renders again only the seconds it changes. `mp4` redirects to the MP4 once it rendered, for videos of up to 15 seconds. Video links are for the Scale and Enterprise plans.

```php
$videoUrl = $client->generateVideoSignedUrl('tpl_xxxxxxxxx', [
    'modifications' => [
        'title' => 'Dynamic Title'
    ],
]);

// Safari plays HLS in a <video>; other browsers need an HLS player such as hls.js
echo "<video src='{$videoUrl}' controls></video>";

$mp4Url = $client->generateVideoSignedUrl('tpl_xxxxxxxxx', ['format' => 'mp4']);
```

### Error Handling

```php
$result = $client->createImage('tpl_xxxxxxxxx');

if (isset($result['error'])) {
    $error = $result['error'];
    echo "Error Code: " . $error['code'] . "\n";
    echo "Message: " . $error['message'] . "\n";
    echo "Docs: " . $error['docs'] . "\n";
} else {
    file_put_contents('output.png', $result['result']);
}
```

## API Reference

### Constructor

```php
new Client(string $apiKey, array $options = [])
```

**Options:**
- `baseUrl` (string): API base URL
- `timeout` (float): Request timeout in seconds

### Methods of the API

Each method returns `['result' => ...]`, or `['error' => ['code', 'message', 'docs', ...]]`. The PHPDoc of a method describes its options. This table comes from the API spec.

<!-- methods:start -->
| Method | What it does | `result` |
| --- | --- | --- |
| `createImage(string $templateId, array $options = []): array` | Render a template as an image and return the image file in the response body. | the bytes of the file |
| `createPdf(string $templateId, array $options = []): array` | Render a template as a PDF and return the PDF file in the response body. | the bytes of the file |
| `createStoredImage(string $templateId, array $options = []): array` | Render a template as an image, save the file, and return its URL. | the `url` of the file |
| `createStoredPdf(string $templateId, array $options = []): array` | Render a template as a PDF, save the file, and return its URL. | the `url` of the file |
| `getInfo(): array` | Return the id, name, and creation date of the workspace that owns the API key. | `{id, name, createdAt}` |
| `getTemplate(string $id): array` | Return one template with its layers: the name, the fields that a modification can change, and the value of each. | `{name, id, layers}` |
| `getVideo(string $id): array` | Read a video of `POST /v1/templates/renderVideo` by its id: its status, and its URL once it is done. | `{id, status, url?, error?}` |
| `listTemplates(array $options = []): array` | List the templates of the workspace that owns the API key. | a list of `{name, id, layers?}` |
<!-- methods:end -->

### Video and signed URL methods

| Method | What it does |
| --- | --- |
| `renderVideo(string $templateId, array $options = []): Generator` | Renders a video and yields `['type' => 'created', 'id']`, `['type' => 'queued', 'ahead']`, `['type' => 'progress', 'frame', 'totalFrames', 'progress']`, then `['type' => 'done', 'url']` or `['type' => 'error', 'error']`. |
| `renderAndWaitVideo(string $templateId, array $options = []): array` | Renders a video and returns the URL of the MP4. |
| `createVideo(string $templateId, array $modifications = []): array` | Starts a video and returns `['id', 'status' => 'queued']` at once. |
| `watchVideo(string $id): Generator` | Yields the events of `renderVideo` again, from the latest one, without `created`. |
| `generateImageSignedUrl(string $templateId, array $options = []): string` | Makes the URL of an image, without a request. Options: `modifications`, `format` (`png`, `jpeg`, `webp`), `quality` (1-100, for `jpeg` and `webp`), `frame` (the frame of a video template to draw, from 0), `nocache`. |
| `generateVideoSignedUrl(string $templateId, array $options = []): string` | Makes the URL of a video, without a request. Options: `modifications`, `format` (`m3u8`, the default, or `mp4`), `nocache`. |

## Examples

### Generate Multiple Images

```php
$products = [
    ['name' => 'Product A', 'price' => '$29.99'],
    ['name' => 'Product B', 'price' => '$39.99'],
];

foreach ($products as $i => $product) {
    $result = $client->createImage('tpl_product_banner', [
        'modifications' => [
            'product_name' => $product['name'],
            'price' => $product['price']
        ]
    ]);
    
    if (isset($result['result'])) {
        file_put_contents("banner_{$i}.png", $result['result']);
    }
}
```

### Email Campaigns

```php
foreach ($recipients as $recipient) {
    $signedUrl = $client->generateImageSignedUrl('tpl_email_header', [
        'modifications' => [
            'name' => "Hi, {$recipient['name']}!"
        ]
    ]);
    // Use $signedUrl in email HTML
}
```

## Development

`src/Generated/` and `src/Types/Modification.php` come from the API spec: run `bun run sdks:generate` in the Bannerify repository, do not edit them. `composer test` checks every request against `testdata/requests.json`. After a new file in `src/`, run `composer dump-autoload`.

## Documentation

Full documentation available at [https://bannerify.co/docs/sdk/php/overview](https://bannerify.co/docs/sdk/php/overview)

## Support

- Documentation: https://bannerify.co/docs
- Issues: https://github.com/bannerify/bannerify-php/issues
- Email: support@bannerify.co

## License

MIT License - see LICENSE file for details
