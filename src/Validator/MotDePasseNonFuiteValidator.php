<?php

namespace App\Validator;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotCompromisedPassword;
use Symfony\Component\Validator\Constraints\NotCompromisedPasswordValidator;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[WithMonologChannel('securite')]
final class MotDePasseNonFuiteValidator extends NotCompromisedPasswordValidator
{
    public function __construct(
        #[Autowire(service: 'base_des_fuites.client')]
        HttpClientInterface $baseDesFuites,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($baseDesFuites);
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof NotCompromisedPassword || !$constraint->skipOnError) {
            parent::validate($value, $constraint);

            return;
        }

        // skipOnError de Symfony accepte sans rien dire : une panne qui dure, ou un serveur qui ne joint pas la base,
        // passerait inaperçue
        $sansIgnorer = clone $constraint;
        $sansIgnorer->skipOnError = false;

        try {
            parent::validate($value, $sansIgnorer);
        } catch (ExceptionInterface $erreur) {
            // Le type de l'erreur, pas son message, qui contient le début de l'empreinte du mot de passe
            $this->logger->warning('Mot de passe accepté sans vérification des fuites : la base ne répond pas', [
                'erreur' => $erreur::class,
            ]);
        }
    }
}
