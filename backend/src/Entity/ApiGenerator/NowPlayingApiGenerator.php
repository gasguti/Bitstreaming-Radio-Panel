<?php

declare(strict_types=1);

namespace App\Entity\ApiGenerator;

use App\Cache\NowPlayingCache;
use App\Container\LoggerAwareTrait;
use App\Entity\Api\NowPlaying\CurrentSong;
use App\Entity\Api\NowPlaying\Listeners;
use App\Entity\Api\NowPlaying\Live;
use App\Entity\Api\NowPlaying\NowPlaying;
use App\Entity\Api\ResolvableUrl;
use App\Entity\Repository\SongHistoryRepository;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\Repository\StationStreamerBroadcastRepository;
use App\Entity\Song;
use App\Entity\Station;
use App\Entity\StationQueue;
use App\Http\Router;
use App\Radio\Adapters;
use Exception;
use GuzzleHttp\Psr7\Uri;
use NowPlaying\Result\Result;
use Psr\Http\Message\UriInterface;
use RuntimeException;

final class NowPlayingApiGenerator
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly SongApiGenerator $songApiGenerator,
        private readonly SongHistoryApiGenerator $songHistoryApiGenerator,
        private readonly StationApiGenerator $stationApiGenerator,
        private readonly StationQueueApiGenerator $stationQueueApiGenerator,
        private readonly SongHistoryRepository $historyRepo,
        private readonly StationQueueRepository $queueRepo,
        private readonly StationStreamerBroadcastRepository $broadcastRepo,
        private readonly Adapters $adapters,
        private readonly Router $router,
        private readonly NowPlayingCache $nowPlayingCache
    ) {
    }

    public function __invoke(
        Station $station,
        Result $npResult,
        ?NowPlaying $npOld
    ): NowPlaying {
        $baseUri = new Uri('');

        // Only update songs directly from NP results if we're not getting them fed to us from the backend.
        $updateSongFromNowPlaying = !$station->backend_type->isEnabled();

        if ($updateSongFromNowPlaying && empty($npResult->currentSong->text)) {
            return $this->offlineApi($station, $baseUri);
        }

        $np = new NowPlaying();

        if ($updateSongFromNowPlaying) {
            $np->is_online = $npResult->meta->online;
        } else {
            // BRP-FORK: is_online = backendRunning || streamerLive || hasListeners (antes solo isRunning,
            // marcaba offline estaciones jingle-only con Liquidsoap vivo). No eliminar en merge upstream.
            $backendRunning = $this->adapters->getBackendAdapter($station)?->isRunning($station) ?? false;
            $streamerLive = null !== $station->current_streamer;
            $hasListeners = ($npResult->listeners->total ?? 0) > 0;
            $np->is_online = $backendRunning || $streamerLive || $hasListeners;
        }

        $isOnline = $np->is_online;

        $np->station = $this->stationApiGenerator->__invoke($station, $baseUri);
        $np->listeners = new Listeners(
            total: $npResult->listeners->total,
            unique: $npResult->listeners->unique
        );

        try {
            if ($updateSongFromNowPlaying) {
                $this->historyRepo->updateSongFromNowPlaying(
                    $station,
                    Song::createFromNowPlayingSong($npResult->currentSong)
                );
            }

            $this->historyRepo->updateListenersFromNowPlaying(
                $station,
                $np->listeners->current
            );

            $history = $this->historyRepo->getVisibleHistory(
                $station,
                $station->api_history_items + 1
            );

            $currentSong = array_shift($history);

            if (null === $currentSong) {
                // BRP-FORK: debug + offlineApi en vez de throw 'No current song.' (spam 2.4k/dia).
                // Propaga is_online: estaciones jingle-only no tienen cancion visible pero Liquidsoap vive.
                // No eliminar en merge upstream.
                $this->logger->debug('No current song for station.', ['station_id' => $station->id]);

                return $this->offlineApi($station, $baseUri, $isOnline);
            }
        } catch (Exception $e) {
            $this->logger->error($e->getMessage(), ['exception' => $e]);

            // BRP-FORK: propagar is_online tambien en la ruta de excepcion.
            // No eliminar en merge upstream.
            return $this->offlineApi($station, $baseUri, $isOnline);
        }

        $apiCurrentSong = new CurrentSong();
        $apiCurrentSong = $this->songHistoryApiGenerator->__invoke(
            record: $currentSong,
            baseUri: $baseUri,
            allowRemoteArt: true,
            isNowPlaying: true,
            objectToPopulate: $apiCurrentSong
        );

        $np->now_playing = $apiCurrentSong;

        $np->song_history = $this->songHistoryApiGenerator->fromArray(
            $history,
            $baseUri,
            true
        );

        $nextVisibleSong = $this->queueRepo->getNextVisible($station);
        if (null === $nextVisibleSong) {
            $np->playing_next = $npOld->playing_next ?? null;
        } else {
            $np->playing_next = ($this->stationQueueApiGenerator)(
                $nextVisibleSong,
                $baseUri,
                true
            );
        }

        // Detect and report live DJ status
        $currentStreamer = $station->current_streamer;

        if (null !== $currentStreamer) {
            $live = new Live();
            $live->is_live = true;
            $live->streamer_name = $currentStreamer->display_name;
            $live->broadcast_start = $this->broadcastRepo->getLatestBroadcast($station)
                ?->timestampStart?->getTimestamp();

            if (0 !== $currentStreamer->art_updated_at) {
                $live->art = new ResolvableUrl(
                    $this->router->namedAsUri(
                        routeName: 'api:stations:streamer:art',
                        routeParams: [
                            'station_id' => $station->short_name,
                            'id' => $currentStreamer->id,
                            'timestamp' => $currentStreamer->art_updated_at,
                        ],
                    )
                );
            }

            $np->live = $live;

            // If a live streamer is connected, the stream is always online.
            $np->is_online = true;
        } else {
            $np->live = new Live();
        }

        $np->update();
        return $np;
    }

    public function currentOrEmpty(
        Station $station
    ): NowPlaying {
        $np = $this->nowPlayingCache->getForStation($station);
        return $np ?? $this->offlineApi($station);
    }

    private function offlineApi(
        Station $station,
        ?UriInterface $baseUri = null,
        bool $isOnline = false
    ): NowPlaying {
        $np = new NowPlaying();

        // BRP-FORK: propagar is_online calculado por el caller (antes se descartaba y
        // estaciones jingle-only con Liquidsoap vivo salian offline). No eliminar en merge upstream.
        $np->is_online = $isOnline;

        $np->station = $this->stationApiGenerator->__invoke($station, $baseUri);
        $np->listeners = new Listeners();

        // BRP-FORK: si esta online pero sin cancion visible (jingle-only), mostrar el
        // nombre de la estacion en vez de "Station Offline". No eliminar en merge upstream.
        $offlineText = $isOnline
            ? ($station->name ?: $station->branding_config->offline_text)
            : $station->branding_config->offline_text;
        $songObj = Song::createOffline($offlineText);

        $offlineApiNowPlaying = new CurrentSong();
        $offlineApiNowPlaying->sh_id = 0;
        $offlineApiNowPlaying->song = $this->songApiGenerator->__invoke(
            song: $songObj,
            station: $station,
            baseUri: $baseUri
        );
        $np->now_playing = $offlineApiNowPlaying;

        $np->song_history = $this->songHistoryApiGenerator->fromArray(
            $this->historyRepo->getVisibleHistory($station),
            $baseUri,
            true
        );

        $nextVisible = $this->queueRepo->getNextVisible($station);
        if ($nextVisible instanceof StationQueue) {
            $np->playing_next = ($this->stationQueueApiGenerator)(
                $nextVisible,
                $baseUri,
                true
            );
        }

        $np->live = new Live();

        $np->update();
        return $np;
    }
}
