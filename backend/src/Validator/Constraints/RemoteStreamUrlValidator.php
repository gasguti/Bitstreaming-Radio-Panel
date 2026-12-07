<?php

declare(strict_types=1);

namespace App\Validator\Constraints;

use App\Entity\Enums\PlaylistRemoteTypes;
use App\Entity\StationPlaylist;
use App\Entity\StationRemote;
use App\Utilities\Urls;
use App\Utilities\UserUrlFilter;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Throwable;

// BRP-FORK: detección y validación de URLs remotas de audio. No eliminar en merge upstream.
final class RemoteStreamUrlValidator extends ConstraintValidator
{
    public function __construct(
        private readonly Client $httpClient,
        private readonly UserUrlFilter $userUrlFilter
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof RemoteStreamUrl) {
            throw new UnexpectedTypeException($constraint, RemoteStreamUrl::class);
        }

        $url = null;
        $context = 'Remote URL';

        if ($value instanceof StationPlaylist) {
            if ($value->source->value !== 'remote_url') {
                return;
            }
            $url = $value->remote_url;
            $context = 'Remote Playlist URL';
        } elseif ($value instanceof StationRemote) {
            $url = $value->url;
            $mount = $value->mount;
            if (!empty($mount)) {
                $url = rtrim((string)$url, '/') . '/' . ltrim($mount, '/');
            }
            $context = 'Remote Relay URL';
        } else {
            throw new UnexpectedTypeException($value, StationPlaylist::class . '|' . StationRemote::class);
        }

        if (empty($url)) {
            return;
        }

        try {
            $filtered = $this->userUrlFilter->filterSensitiveUserUrl($url, $context);
            $uri = Urls::parseUserUrl($filtered, $context);
        } catch (Throwable $e) {
            $this->context->buildViolation($e->getMessage())
                ->atPath('remote_url')
                ->addViolation();
            return;
        }

        $detected = $this->detect((string)$uri);

        if (null === $detected) {
            $this->context->buildViolation(__('The URL does not return audio content.'))
                ->atPath('remote_url')
                ->addViolation();
            return;
        }

        if ($value instanceof StationPlaylist) {
            $value->remote_type = $detected;
        }
    }

    private function detect(string $url): ?PlaylistRemoteTypes
    {
        try {
            $response = $this->httpClient->request('GET', $url, [
                RequestOptions::HEADERS => [
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                    'Range' => 'bytes=0-1023',
                ],
                RequestOptions::TIMEOUT => 5.0,
                RequestOptions::CONNECT_TIMEOUT => 3.0,
                RequestOptions::ALLOW_REDIRECTS => ['max' => 3],
                RequestOptions::STREAM => true,
            ]);
        } catch (Throwable) {
            return null;
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 400) {
            return null;
        }

        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        if (str_contains($contentType, 'text/html')) {
            return null;
        }

        if (str_contains($contentType, 'audio/x-mpegurl') || str_contains($contentType, 'audio/x-scpls')) {
            return PlaylistRemoteTypes::Playlist;
        }

        if (str_contains($contentType, 'application/vnd.apple.mpegurl')) {
            return PlaylistRemoteTypes::Other;
        }

        if (str_contains($contentType, 'audio/') || str_contains($contentType, 'application/octet-stream')) {
            $body = (string)$response->getBody();
            if (str_contains($body, '<!DOCTYPE') || str_contains($body, '<html')) {
                return null;
            }
            if (str_contains($body, '#EXTM3U')) {
                return PlaylistRemoteTypes::Playlist;
            }
            if (str_contains($body, '[playlist]')) {
                return PlaylistRemoteTypes::Playlist;
            }
            return PlaylistRemoteTypes::Stream;
        }

        return null;
    }
}
