<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InSpace\NovaPublishing\Security\OutboundUrlGuard;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Downloads a delivered image and stores it in FAL (default storage, folder "nova/").
 * Identical bytes already in the storage are reused (sys_file.sha1), so a replay or a
 * second delivery with the same image never duplicates files.
 *
 * Every hop (the URL and each redirect) must pass OutboundUrlGuard: https, public address,
 * connection pinned to the checked address. The body is written to a temporary file and
 * limited to MAX_BYTES.
 */
final class ImageImporter
{
    private const MAX_BYTES = 15 * 1024 * 1024;
    private const MAX_REDIRECTS = 3;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/avif' => 'avif'];

    private readonly OutboundUrlGuard $guard;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly StorageRepository $storageRepository,
        private readonly ConnectionPool $connectionPool,
        ?OutboundUrlGuard $guard = null,
    ) {
        $this->guard = $guard ?? OutboundUrlGuard::fromEnvironment();
    }

    /** @return int sys_file uid */
    public function import(string $url): int
    {
        $tmp = GeneralUtility::tempnam('nova_img_');
        try {
            $response = $this->download($url, $tmp);
            $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
            if (!isset(self::TYPES[$type])) {
                throw new NativeWriteFailed('image_type', 'Delivered image has unsupported type ' . $type . '.');
            }
            clearstatcache(true, $tmp);
            $size = (int)@filesize($tmp);
            if ($size === 0 || $size > self::MAX_BYTES) {
                throw new NativeWriteFailed('image_size', $size === 0 ? 'Delivered image is empty.' : 'Delivered image is too large.');
            }
            $type = self::sniffedType($tmp, $type);

            $storage = $this->storageRepository->getDefaultStorage();
            if ($storage === null) {
                throw new NativeWriteFailed('image_storage', 'TYPO3 has no default file storage for delivered images.');
            }
            $existing = $this->connectionPool->getConnectionForTable('sys_file')
                ->select(['uid'], 'sys_file', ['sha1' => sha1_file($tmp), 'storage' => $storage->getUid(), 'missing' => 0])->fetchOne();
            if ($existing !== false) {
                return (int)$existing;
            }

            $base = pathinfo((string)parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME) ?: 'nova-image';
            $name = (trim(substr(preg_replace('/[^a-z0-9-]+/', '-', strtolower($base)), 0, 80), '-') ?: 'nova-image') . '.' . self::TYPES[$type];
            $folder = $storage->hasFolder('nova') ? $storage->getFolder('nova') : $storage->createFolder('nova');
            return $storage->addFile($tmp, $folder, $name, DuplicationBehavior::RENAME)->getUid();
        } finally {
            if (is_file($tmp)) {
                GeneralUtility::unlink_tempfile($tmp);
            }
        }
    }

    /**
     * The type the file's bytes show, not just what the server declared: it must be a supported
     * image type, and TYPO3 must accept its extension as an image
     * ($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext']). The file is named after this type, so
     * a mislabelled JPEG served as PNG still works, but markup or a script served as an image never does.
     *
     * @throws NativeWriteFailed
     */
    public static function sniffedType(string $file, string $declared): string
    {
        $sniffed = strtolower((string)(new \finfo(FILEINFO_MIME_TYPE))->file($file));
        if (!isset(self::TYPES[$sniffed])) {
            throw new NativeWriteFailed('image_type', sprintf('Delivered image (declared %s) is not a supported image; its content looks like %s.', $declared, $sniffed ?: 'unknown'));
        }
        $allowed = array_map(trim(...), explode(',', strtolower((string)($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] ?? 'gif,jpg,jpeg,png,webp'))));
        $extension = self::TYPES[$sniffed];
        if (!in_array($extension, $allowed, true) && !($extension === 'jpg' && in_array('jpeg', $allowed, true))) {
            throw new NativeWriteFailed('image_type', sprintf('This TYPO3 site does not accept .%s images (GFX imagefile_ext).', $extension));
        }
        return $sniffed;
    }

    /**
     * Downloads into $sink, following up to MAX_REDIRECTS redirects itself and checking every hop.
     * The body goes to a file, never into memory; a declared size over the limit aborts at the headers.
     */
    private function download(string $url, string $sink): ResponseInterface
    {
        for ($hop = 0; ; $hop++) {
            try {
                $target = $this->guard->resolve($url, 'The image URL');
            } catch (\InvalidArgumentException $e) {
                throw new NativeWriteFailed('image_url', $e->getMessage());
            }
            $tooLarge = false;
            $limit = static function (int $declared) use (&$tooLarge): void {
                if ($declared > self::MAX_BYTES) {
                    $tooLarge = true;
                    throw new \LengthException('Delivered image is too large.');
                }
            };
            $options = [
                'http_errors' => false,
                'timeout' => 30,
                'allow_redirects' => false,
                'sink' => $sink,
                // Declared size over the limit: stop at the headers. Undeclared (chunked): stop while downloading.
                'on_headers' => static fn (ResponseInterface $headers) => $limit((int)$headers->getHeaderLine('Content-Length')),
                'progress' => static fn ($total, $downloaded) => $limit((int)$downloaded),
            ];
            // Pin the connection to the checked address (cURL handler; TYPO3's default when ext-curl is present).
            if ($target['ip'] !== '' && function_exists('curl_exec')) {
                $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
                $options['curl'] = [CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $ip]];
            }
            try {
                $response = $this->requestFactory->request($url, 'GET', $options);
            } catch (\Throwable $e) {
                // Guzzle wraps an exception from these callbacks differently per version; the flag is reliable.
                if ($tooLarge) {
                    throw new NativeWriteFailed('image_size', 'Delivered image is too large.');
                }
                throw $e;
            }
            $status = $response->getStatusCode();
            if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
                if ($hop >= self::MAX_REDIRECTS) {
                    throw new NativeWriteFailed('image_download', 'Image download was redirected too often.');
                }
                $url = (string)UriResolver::resolve(new Uri($url), new Uri($response->getHeaderLine('Location')));
                continue;
            }
            if ($status !== 200) {
                throw new NativeWriteFailed('image_download', sprintf('Image download failed with HTTP %d.', $status));
            }
            return $response;
        }
    }
}
