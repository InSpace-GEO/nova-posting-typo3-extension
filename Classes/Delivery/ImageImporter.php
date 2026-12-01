<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Downloads a delivered image and stores it in FAL (default storage, folder "nova/").
 * Identical bytes already in the storage are reused (sys_file.sha1), so a replay or a
 * second delivery with the same image never duplicates files.
 */
final class ImageImporter
{
    private const MAX_BYTES = 15 * 1024 * 1024;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/avif' => 'avif'];

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly StorageRepository $storageRepository,
        private readonly ConnectionPool $connectionPool,
    ) {}

    /** @return int sys_file uid */
    public function import(string $url): int
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new NativeWriteFailed('image_url', 'Image URL is not http(s).');
        }
        $response = $this->requestFactory->request($url, 'GET', ['http_errors' => false, 'timeout' => 30, 'allow_redirects' => ['max' => 3]]);
        if ($response->getStatusCode() !== 200) {
            throw new NativeWriteFailed('image_download', sprintf('Image download failed with HTTP %d.', $response->getStatusCode()));
        }
        $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
        if (!isset(self::TYPES[$type])) {
            throw new NativeWriteFailed('image_type', 'Delivered image has unsupported type ' . $type . '.');
        }
        $bytes = (string)$response->getBody();
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new NativeWriteFailed('image_size', 'Delivered image is empty or too large.');
        }

        $storage = $this->storageRepository->getDefaultStorage();
        if ($storage === null) {
            throw new NativeWriteFailed('image_storage', 'TYPO3 has no default file storage for delivered images.');
        }
        $existing = $this->connectionPool->getConnectionForTable('sys_file')
            ->select(['uid'], 'sys_file', ['sha1' => sha1($bytes), 'storage' => $storage->getUid(), 'missing' => 0])->fetchOne();
        if ($existing !== false) {
            return (int)$existing;
        }

        $base = pathinfo((string)parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME) ?: 'nova-image';
        $name = substr(preg_replace('/[^a-z0-9-]+/', '-', strtolower($base)), 0, 80) . '.' . self::TYPES[$type];
        $tmp = GeneralUtility::tempnam('nova_img_');
        file_put_contents($tmp, $bytes);
        try {
            $folder = $storage->hasFolder('nova') ? $storage->getFolder('nova') : $storage->createFolder('nova');
            return $storage->addFile($tmp, $folder, $name, DuplicationBehavior::RENAME)->getUid();
        } finally {
            if (is_file($tmp)) {
                GeneralUtility::unlink_tempfile($tmp);
            }
        }
    }
}
