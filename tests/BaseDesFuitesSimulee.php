<?php

namespace App\Tests;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Remplace Have I Been Pwned dans les tests (mock_response_factory) : aucun mot de passe n'a fuité, sauf ceux de
 * fuite(). L'état est statique, car le noyau recrée ce service à chaque requête ; ApiTestCase le remet à zéro.
 */
final class BaseDesFuitesSimulee
{
    /** @var list<string> */
    private static array $fuites = [];

    private static ?string $panne = null;

    /** @var array<string, mixed>|null */
    private static ?array $derniereRequete = null;

    public static function reinitialiser(): void
    {
        self::$fuites = [];
        self::$panne = null;
        self::$derniereRequete = null;
    }

    public static function fuite(string $motDePasse): void
    {
        self::$fuites[] = $motDePasse;
    }

    /**
     * « erreur » : le service répond 503 ; « lenteur » : il ne répond pas avant le délai.
     */
    public static function panne(string $panne): void
    {
        self::$panne = $panne;
    }

    /**
     * Options de la dernière requête reçue (délais compris), ou null si la base n'a pas été interrogée.
     *
     * @return array<string, mixed>|null
     */
    public static function derniereRequete(): ?array
    {
        return self::$derniereRequete;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $methode, string $url, array $options): ResponseInterface
    {
        self::$derniereRequete = ['url' => $url] + $options;

        if ('erreur' === self::$panne) {
            return new MockResponse('', ['http_code' => 503]);
        }

        if ('lenteur' === self::$panne) {
            // Une chaîne vide produite par le corps est un délai dépassé pour MockResponse
            return new MockResponse((static function () { yield ''; })());
        }

        $prefixe = substr($url, -5);
        $lignes = [];
        foreach (self::$fuites as $motDePasse) {
            $empreinte = strtoupper(sha1($motDePasse));
            if (str_starts_with($empreinte, $prefixe)) {
                $lignes[] = substr($empreinte, 5).':3';
            }
        }

        // Une ligne qui ne correspond à aucun mot de passe, comme les lignes de remplissage du vrai service
        $lignes[] = str_repeat('0', 35).':0';

        return new MockResponse(implode("\r\n", $lignes));
    }
}
