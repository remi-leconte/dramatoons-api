<?php

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Hacheur « natif » de security.yaml, appliqué au mot de passe en NFC : une lettre accentuée tapée en un caractère ou
 * suivie de son accent donne le même mot de passe (NIST SP 800-63B-4, § 3.1.1.2).
 */
final class HacheurMotDePasse implements PasswordHasherInterface
{
    private ?PasswordHasherInterface $natif = null;

    /**
     * @param \Closure(): PasswordHasherFactoryInterface $fabrique la fabrique contient ce hacheur : différée, sinon
     *                                                             référence circulaire
     */
    public function __construct(
        #[AutowireServiceClosure('security.password_hasher_factory')]
        private readonly \Closure $fabrique,
    ) {
    }

    /**
     * Le mot de passe tel quel quand il n'est pas de l'UTF-8 valide : le hacheur le refuse alors comme un autre.
     */
    public static function normaliser(#[\SensitiveParameter] string $motDePasse): string
    {
        $normalise = \Normalizer::normalize($motDePasse, \Normalizer::FORM_C);

        return false === $normalise ? $motDePasse : $normalise;
    }

    public function hash(#[\SensitiveParameter] string $plainPassword): string
    {
        return $this->natif()->hash(self::normaliser($plainPassword));
    }

    /**
     * Second essai tel que tapé : une empreinte faite avant la normalisation à partir d'un mot de passe décomposé.
     * Limite acceptée : celle-ci n'accepte pas la forme composée, jusqu'au prochain changement de mot de passe, car
     * needsRehash() ne voit que l'empreinte. Le second essai ne dépend que du mot tapé, et compte dans la limite des
     * tentatives comme le premier.
     */
    public function verify(string $hashedPassword, #[\SensitiveParameter] string $plainPassword): bool
    {
        $normalise = self::normaliser($plainPassword);
        if ($this->natif()->verify($hashedPassword, $normalise)) {
            return true;
        }

        return $normalise !== $plainPassword && $this->natif()->verify($hashedPassword, $plainPassword);
    }

    public function needsRehash(string $hashedPassword): bool
    {
        return $this->natif()->needsRehash($hashedPassword);
    }

    private function natif(): PasswordHasherInterface
    {
        return $this->natif ??= ($this->fabrique)()->getPasswordHasher('natif');
    }
}
