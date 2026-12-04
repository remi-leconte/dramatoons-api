<?php

namespace App\Encoder;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Encoder\DecoderInterface;

/**
 * Décodeur du format multipart, repris de la documentation d'API Platform (« Handling File Upload ») :
 * API Platform ne lit pas ce format lui-même
 */
final class MultipartDecoder implements DecoderInterface
{
    public const FORMAT = 'multipart';

    public function __construct(private readonly RequestStack $requestStack) {}

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>|null
     */
    public function decode(string $data, string $format, array $context = []): ?array
    {
        $request = $this->requestStack->getCurrentRequest();

        if (!$request) {
            return null;
        }

        // Les champs texte d'un envoi multipart sont encodés en JSON. Limite acceptée : un champ texte qui n'est pas du
        // JSON, ou un champ tableau, fait répondre 500 au lieu de 400 ; le front n'envoie que le fichier
        return array_map(
            static fn (string $element): mixed => json_decode($element, true, flags: \JSON_THROW_ON_ERROR),
            $request->request->all()
        ) + $request->files->all();
    }

    public function supportsDecoding(string $format): bool
    {
        return self::FORMAT === $format;
    }
}
