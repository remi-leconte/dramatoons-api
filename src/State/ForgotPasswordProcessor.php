<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\ForgotPasswordInput;
use App\Repository\UserRepository;
use App\Service\UserMailer;
use SymfonyCasts\Bundle\ResetPassword\Exception\TooManyPasswordRequestsException;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * @implements ProcessorInterface<ForgotPasswordInput, null>
 */
final class ForgotPasswordProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserMailer $userMailer,
        private readonly ResetPasswordHelperInterface $resetPasswordHelper
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $user = $this->userRepository->findOneBy(['email' => $data->email]);

        if (!$user) {
            return null;
        }

        try {
            $jeton = $this->resetPasswordHelper->generateResetToken($user);
        } catch (TooManyPasswordRequestsException) {
            // Même réponse qu'un envoi : ne pas révéler que l'adresse a un compte. Vaut aussi pour l'envoi par un
            // administrateur, qui ne sait donc pas qu'aucun email n'est parti
            return null;
        }

        $this->userMailer->sendForgotPasswordEmail($user, $jeton);

        return null;
    }
}
