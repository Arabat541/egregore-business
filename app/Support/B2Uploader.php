<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Envoi d'un fichier dans un bucket Backblaze B2 par l'API native (sans bibliothèque).
 *
 * La clé doit être limitée à un seul bucket : on le lit dans la réponse d'autorisation,
 * il n'y a donc pas d'identifiant de bucket à saisir. Elle n'a pas besoin du droit de
 * supprimer : la règle de cycle de vie du bucket efface les vieilles copies.
 */
final class B2Uploader
{
    private const AUTHORIZE_URL = 'https://api.backblazeb2.com/b2api/v3/b2_authorize_account';

    public static function isConfigured(): bool
    {
        return (string) config('maintenance.backup.b2.key_id') !== ''
            && (string) config('maintenance.backup.b2.application_key') !== '';
    }

    /** @throws RuntimeException avec un message lisible si l'envoi échoue */
    public static function upload(string $path): void
    {
        if (!is_file($path)) {
            throw new RuntimeException("Fichier introuvable : {$path}");
        }

        [$apiUrl, $token, $bucketId] = self::authorize();
        $sha1 = sha1_file($path);

        // B2 demande de reprendre une nouvelle adresse d'envoi quand un envoi échoue.
        $lastError = '';
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $target = self::request(fn() => Http::withHeaders(['Authorization' => $token])
                ->post("{$apiUrl}/b2api/v3/b2_get_upload_url", ['bucketId' => $bucketId]), "obtention de l'adresse d'envoi");

            try {
                $response = Http::timeout(300)
                    ->withHeaders([
                        'Authorization'     => $target->json('authorizationToken'),
                        'X-Bz-File-Name'    => rawurlencode(basename($path)),
                        'X-Bz-Content-Sha1' => $sha1,
                    ])
                    // shortcut: fichier lu en mémoire, adapté aux sauvegardes actuelles (~2 Mo) ;
                    // au-delà de quelques centaines de Mo, passer à l'envoi en plusieurs parties de B2.
                    ->withBody(file_get_contents($path), 'b2/x-auto')
                    ->post((string) $target->json('uploadUrl'));
            } catch (ConnectionException $e) {
                $lastError = $e->getMessage();
                continue;
            }

            if ($response->successful()) {
                return;
            }
            $lastError = "HTTP {$response->status()} " . ($response->json('message') ?? '');
        }

        throw new RuntimeException('Envoi vers Backblaze B2 impossible : ' . trim($lastError));
    }

    /** @return array{0: string, 1: string, 2: string} [apiUrl, jeton, bucketId] */
    private static function authorize(): array
    {
        $response = self::request(fn() => Http::withBasicAuth(
            (string) config('maintenance.backup.b2.key_id'),
            (string) config('maintenance.backup.b2.application_key'),
        )->get(self::AUTHORIZE_URL), 'connexion (vérifiez B2_KEY_ID et B2_APPLICATION_KEY)');

        // Clé limitée à un bucket : B2 renvoie son identifiant ; clé « tous les buckets » : null.
        $bucketId = (string) $response->json('apiInfo.storageApi.bucketId', '');
        if ($bucketId === '') {
            throw new RuntimeException('La clé Backblaze doit être limitée à un seul bucket (réglage « Allow access to Bucket(s) » à la création de la clé).');
        }

        return [
            (string) $response->json('apiInfo.storageApi.apiUrl'),
            (string) $response->json('authorizationToken'),
            $bucketId,
        ];
    }

    private static function request(callable $call, string $step): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new RuntimeException("Backblaze B2 injoignable ({$step}) : {$e->getMessage()}");
        }

        if (!$response->successful()) {
            throw new RuntimeException("Backblaze B2 a répondu une erreur ({$step}) : HTTP {$response->status()} " . ($response->json('message') ?? ''));
        }

        return $response;
    }
}
