<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\LienMotDePasseInput;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * @implements ProcessorInterface<LienMotDePasseInput, null>
 */
final class LienMotDePasseProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        try {
            $this->resetPasswordHelper->validateTokenAndFetchUser((string) $data->token);
        } catch (ResetPasswordExceptionInterface $exception) {
            // Pas 404 : c'est la réponse d'une API revenue à une version sans cette adresse, que le site ne doit pas
            // confondre avec un lien refusé
            throw new BadRequestHttpException('Ce lien a expiré ou n\'est plus valable.', $exception);
        }

        return null;
    }
}
