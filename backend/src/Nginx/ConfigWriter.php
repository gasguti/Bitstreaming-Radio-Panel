<?php

declare(strict_types=1);

namespace App\Nginx;

use App\Entity\Station;
use App\Event\Nginx\WriteNginxConfiguration;
use App\Radio\Enums\BackendAdapters;
use App\Radio\Enums\FrontendAdapters;
use App\Radio\Frontend\Blocklist\BlocklistParser;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class ConfigWriter implements EventSubscriberInterface
{
    public function __construct(
        private readonly BlocklistParser $blocklistParser
    ) {
    }

    /**
     * @return mixed[]
     */
    public static function getSubscribedEvents(): array
    {
        return [
            WriteNginxConfiguration::class => [
                ['writeRadioSection', 35],
                ['writeWebDjSection', 30],
                ['writeHlsSection', 25],
            ],
        ];
    }

    public function writeRadioSection(WriteNginxConfiguration $event): void
    {
        $station = $event->getStation();

        // Only forward local radio
        if (FrontendAdapters::Remote === $station->frontend_type) {
            return;
        }

        $listenBaseUrl = CustomUrls::getListenUrl($station);
        $listenBaseUrlForRegex = preg_quote($listenBaseUrl);
        $port = $station->frontend_config->port;

        // BRP-FORK: una estación suspendida (is_enabled=false) no tiene
        // frontend escuchando, así que el proxy a 127.0.0.1:{port} devolvería
        // 502 en cada petición de oyente y de monitor. Se responde 410
        // directamente desde nginx, sin tocar el upstream. No eliminar en
        // merge upstream.
        if (!$station->is_enabled) {
            $event->appendBlock(
                <<<NGINX
                # Station is suspended; answer locally instead of proxying a dead frontend.
                location ~ ^({$listenBaseUrlForRegex}|/radio/{$port})(/.*)?\$ {
                    add_header Retry-After 3600 always;

                    return 410;
                }
                NGINX
            );

            return;
        }

        $event->appendBlock(
            <<<NGINX
            location ~ ^({$listenBaseUrlForRegex}|/radio/{$port})\$ {
                return 302 \$uri/;
            }

            location ~ ^({$listenBaseUrlForRegex}|/radio/{$port})/(.*)\$ {
                include proxy_params;
                chunked_transfer_encoding off;

                proxy_intercept_errors    on;
                proxy_next_upstream       error timeout invalid_header;
                proxy_redirect            off;
                proxy_set_header          Cookie "";
                proxy_connect_timeout     60;

                proxy_set_header Host \$host/{$listenBaseUrl};

                set \$args \$args&_ic2=1;
                proxy_pass http://127.0.0.1:{$port}/\$2?\$args;
            }
            NGINX
        );
    }

    public function writeWebDjSection(WriteNginxConfiguration $event): void
    {
        $station = $event->getStation();

        // Only forward Liquidsoap
        if (BackendAdapters::Liquidsoap !== $station->backend_type) {
            return;
        }

        $webDjBaseUrl = preg_quote(CustomUrls::getWebDjUrl($station));
        $autoDjPort = $station->backend_config->dj_port;

        // BRP-FORK: sin backend Liquidsoap no hay WebDJ; el proxy daría 502.
        // No eliminar en merge upstream.
        if (!$station->is_enabled) {
            $event->appendBlock(
                <<<NGINX
                # Station is suspended; answer locally instead of proxying a dead backend.
                location ~ ^({$webDjBaseUrl}|/radio/{$autoDjPort})(/?)(.*)\$ {
                    add_header Retry-After 3600 always;

                    return 410;
                }
                NGINX
            );

            return;
        }

        $event->appendBlock(
            <<<NGINX
            # Reverse proxy the WebDJ connection.
            location ~ ^({$webDjBaseUrl}|/radio/{$autoDjPort})(/?)(.*)\$ {
                include proxy_params;

                proxy_pass http://127.0.0.1:{$autoDjPort}/$3;
            }
            NGINX
        );
    }

    public function writeHlsSection(WriteNginxConfiguration $event): void
    {
        $station = $event->getStation();

        if (!$station->enable_hls) {
            return;
        }

        $hlsBaseUrl = CustomUrls::getHlsUrl($station);

        // BRP-FORK: los segmentos HLS ya emitidos siguen en disco tras
        // suspender, y el `alias` los seguiría sirviendo (la radio se
        // seguiría escuchando). Se corta el location igual que el proxy.
        // No eliminar en merge upstream.
        if (!$station->is_enabled) {
            $event->appendBlock(
                <<<NGINX
                # Station is suspended; do not serve the segments left on disk.
                location {$hlsBaseUrl} {
                    add_header Retry-After 3600 always;

                    return 410;
                }
                NGINX
            );

            return;
        }

        $hlsFolder = $station->getRadioHlsDir();

        $hlsLogPath = self::getHlsLogFile($station);

        if ($this->blocklistParser->isEnabledForHls($station)) {
            $stationId = $station->id;
            $apiKey = $station->adapter_api_key;

            // Explicitly only authenticating the playlist since authenticating every segment
            // could be quite taxing and segment names are quite hard to guess anyways
            $event->appendBlock(
                <<<NGINX
                # Reverse proxy the frontend broadcast.
                location {$hlsBaseUrl} {
                    location ~ \.m3u8$ {
                        auth_request {$hlsBaseUrl}/auth;
                        access_log {$hlsLogPath} hls_json;
                    }

                    add_header 'Access-Control-Allow-Origin' '*';
                    add_header 'Cache-Control' 'no-cache';

                    alias {$hlsFolder};
                    try_files \$uri =404;
                }

                location = {$hlsBaseUrl}/auth {
                    internal;
                    proxy_pass http://127.0.0.1:6010/api/internal/{$stationId}/hls-listener-auth/{$apiKey};
                    proxy_pass_request_body off;
                    proxy_set_header Content-Length "";
                    proxy_set_header X-Real-IP \$remote_addr;
                    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
                }
                NGINX
            );

            return;
        }

        $event->appendBlock(
            <<<NGINX
            # Reverse proxy the frontend broadcast.
            location {$hlsBaseUrl} {
                location ~ \.m3u8$ {
                    access_log {$hlsLogPath} hls_json;
                }

                add_header 'Access-Control-Allow-Origin' '*';
                add_header 'Cache-Control' 'no-cache';

                alias {$hlsFolder};
                try_files \$uri =404;
            }
            NGINX
        );
    }

    public static function getHlsLogFile(Station $station): string
    {
        return $station->getRadioConfigDir() . '/hls.log';
    }
}
