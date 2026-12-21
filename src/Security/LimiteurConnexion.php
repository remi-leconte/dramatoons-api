<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\RateLimiter\PeekableRequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\RateLimiter\DefaultLoginRateLimiter;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Ajoute aux deux compteurs par adresse de Symfony un compteur par login, toutes adresses confondues : un robot ne
 * regagne pas d'essais sur un compte en changeant d'adresse. DefaultLoginRateLimiter est final et n'a aucun réglage
 * pour ignorer l'adresse.
 */
final class LimiteurConnexion implements PeekableRequestRateLimiterInterface
{
    public function __construct(
        private readonly DefaultLoginRateLimiter $parAdresse,
        private readonly RateLimiterFactoryInterface $parLogin,
        #[\SensitiveParameter] private readonly string $secret,
    ) {}

    public function consume(Request $request): RateLimit
    {
        return self::plusContraignante($this->parAdresse->consume($request), $this->compteurDuLogin($request)->consume());
    }

    public function peek(Request $request): RateLimit
    {
        return self::plusContraignante($this->parAdresse->peek($request), $this->compteurDuLogin($request)->consume(0));
    }

    public function reset(Request $request): void
    {
        $this->parAdresse->reset($request);
        $this->compteurDuLogin($request)->reset();
    }

    /**
     * Un nouveau mot de passe choisi par le lien de mot de passe oublié lève le blocage que d'autres ont pu poser.
     * Limite acceptée (workspace#109) : les compteurs par adresse, dont on ignore ici l'adresse du lecteur, restent ;
     * ils se vident seuls en une minute.
     */
    public function debloquerLogin(string $login): void
    {
        $this->parLogin->create($this->cle($login))->reset();
    }

    private function compteurDuLogin(Request $request): LimiterInterface
    {
        return $this->parLogin->create($this->cle((string) $request->attributes->get(SecurityRequestAttributes::LAST_USERNAME, '')));
    }

    /**
     * Mêmes écritures du login regroupées que dans DefaultLoginRateLimiter (majuscules, accents, espaces autour).
     */
    private function cle(string $login): string
    {
        if (preg_match('//u', $login)) {
            $login = \Normalizer::normalize($login, \Normalizer::FORM_KD) ?: $login;
            $login = trim((string) preg_replace('/[\p{Mn}\p{Me}\p{Cf}\p{Cc}]++/u', '', mb_convert_case($login, \MB_CASE_FOLD, 'UTF-8')));
        } else {
            $login = strtolower(trim($login));
        }

        return strtr(substr(base64_encode(hash_hmac('sha256', $login, $this->secret, true)), 0, 8), '/+', '._');
    }

    /**
     * Un refus l'emporte, avec l'attente la plus longue. Sinon, un compteur déjà entamé l'emporte sur un compteur
     * intact : LoginThrottlingListener ne remet rien à zéro après une connexion réussie quand la limite rendue est
     * intacte, et le compteur du login, entamé depuis d'autres adresses, ne repartirait pas de zéro.
     */
    private static function plusContraignante(RateLimit $premiere, RateLimit $seconde): RateLimit
    {
        if ($premiere->isAccepted() !== $seconde->isAccepted()) {
            return $premiere->isAccepted() ? $seconde : $premiere;
        }
        if (!$premiere->isAccepted()) {
            return $premiere->getRetryAfter() >= $seconde->getRetryAfter() ? $premiere : $seconde;
        }

        $intacte = static fn (RateLimit $limite): bool => $limite->getRemainingTokens() === $limite->getLimit();
        if ($intacte($premiere) !== $intacte($seconde)) {
            return $intacte($premiere) ? $seconde : $premiere;
        }

        return $premiere->getRemainingTokens() <= $seconde->getRemainingTokens() ? $premiere : $seconde;
    }
}
