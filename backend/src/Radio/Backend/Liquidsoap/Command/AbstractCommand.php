<?php

declare(strict_types=1);

namespace App\Radio\Backend\Liquidsoap\Command;

use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\Station;
use App\Radio\Enums\BackendAdapters;
use Doctrine\DBAL\Exception\DeadlockDetectedException;
use Doctrine\DBAL\Exception\DriverException;
use LogicException;
use Monolog\LogRecord;
use ReflectionClass;
use Throwable;

abstract class AbstractCommand
{
    use LoggerAwareTrait;
    use EntityManagerAwareTrait;

    public function run(
        Station $station,
        bool $asAutoDj = false,
        ?array $payload = []
    ): mixed {
        if (BackendAdapters::Liquidsoap !== $station->backend_type) {
            throw new LogicException('Station does not use Liquidsoap backend.');
        }

        $this->logger->pushProcessor(
            function (LogRecord $record) use ($station) {
                $record->extra['station'] = [
                    'id' => $station->id,
                    'name' => $station->name,
                ];
                return $record;
            }
        );

        try {
            $className = new ReflectionClass(static::class)->getShortName();
            $this->logger->debug(
                sprintf('Running Internal Command %s', $className),
                [
                    'asAutoDj' => $asAutoDj,
                    'payload' => $payload,
                ]
            );

            // BRP-FORK: retry(3) con backoff+jitter ante Deadlock 1213 (antes cascada EM closed + SAVEPOINT).
            // No eliminar en merge upstream.
            $attempt = 0;
            $maxAttempts = 3;
            while (true) {
                try {
                    return $this->doRun($station, $asAutoDj, $payload ?? []);
                } catch (DeadlockDetectedException | DriverException $e) {
                    if ($e instanceof DriverException && !$e instanceof DeadlockDetectedException && 1213 !== $e->getCode()) {
                        throw $e;
                    }

                    $attempt++;
                    if ($attempt >= $maxAttempts) {
                        throw $e;
                    }

                    $this->logger->warning(
                        sprintf('Deadlock detected in %s, retrying (%d/%d)', $className, $attempt, $maxAttempts),
                        ['exception' => $e, 'station_id' => $station->id]
                    );

                    try {
                        $conn = $this->em->getConnection();
                        if ($conn->isTransactionActive()) {
                            $conn->rollBack();
                        }
                    } catch (Throwable) {
                    }

                    $this->em->clear();
                    $this->em->open();

                    $station = $this->em->find(Station::class, $station->id) ?? $station;

                    usleep(100000 * $attempt + random_int(0, 50000));
                }
            }
        } finally {
            $this->logger->popProcessor();
        }
    }

    abstract protected function doRun(
        Station $station,
        bool $asAutoDj = false,
        array $payload = []
    ): mixed;
}
