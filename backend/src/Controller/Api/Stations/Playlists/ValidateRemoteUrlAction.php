<?php

declare(strict_types=1);

namespace App\Controller\Api\Stations\Playlists;

use App\Controller\SingleActionInterface;
use App\Http\Response;
use App\Http\ServerRequest;
use App\OpenApi;
use App\Validator\Constraints\RemoteStreamUrl;
use App\Validator\Constraints\RemoteStreamUrlValidator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Validator\Context\ExecutionContext;
use Symfony\Component\Validator\Validator\ValidatorInterface;

// BRP-FORK: validación de URL remota desde el formulario. No eliminar en merge upstream.
#[
    OA\Post(
        path: '/station/{station_id}/playlists/validate-remote-url',
        operationId: 'validateRemoteUrl',
        summary: 'Validate that a remote URL returns audio content.',
        tags: [OpenApi::TAG_STATIONS_PLAYLISTS],
        parameters: [
            new OA\Parameter(ref: OpenApi::REF_STATION_ID_REQUIRED),
        ],
        responses: [
            new OpenApi\Response\Success(),
            new OpenApi\Response\AccessDenied(),
            new OpenApi\Response\GenericError(),
        ]
    )
]
final readonly class ValidateRemoteUrlAction implements SingleActionInterface
{
    public function __construct(
        private ValidatorInterface $validator,
        private RemoteStreamUrlValidator $remoteValidator
    ) {
    }

    public function __invoke(
        ServerRequest $request,
        Response $response,
        array $params
    ): ResponseInterface {
        $data = (array)$request->getParsedBody();
        $url = trim((string)($data['url'] ?? ''));

        if (empty($url)) {
            return $response->withJson(['valid' => false, 'message' => 'URL is empty.']);
        }

        $playlist = new \App\Entity\StationPlaylist($request->getStation());
        $playlist->source = \App\Entity\Enums\PlaylistSources::RemoteUrl;
        $playlist->remote_url = $url;

        $violations = $this->validator->validate($playlist);

        if (count($violations) > 0) {
            $messages = [];
            foreach ($violations as $violation) {
                $messages[] = $violation->getMessage();
            }
            return $response->withJson(['valid' => false, 'message' => implode(' ', $messages)]);
        }

        return $response->withJson(['valid' => true, 'remote_type' => $playlist->remote_type?->value]);
    }
}
