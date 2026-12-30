<?php


namespace App\Entity;

use App\Dto\ForgotPasswordInput;
use App\Dto\LienMotDePasseInput;
use App\Dto\ModificationCompteInput;
use App\Dto\MotDePasseFuiteInput;
use App\Dto\ResetPasswordInput;
use App\Dto\SuppressionCompteInput;
use App\State\AnnulationAdresseProcessor;
use App\State\ForgotPasswordProcessor;
use App\State\LienMotDePasseProcessor;
use App\State\MotDePasseFuiteProcessor;
use App\State\ResendVerificationProcessor;
use App\State\ResetPasswordProcessor;
use App\State\SuppressionCompteProcessor;
use App\State\UserDeleteProcessor;
use App\State\UserVerificationProcessor;
use App\State\UserProcessor;
use App\Validator\AdresseEmail;
use App\Validator\GroupesValidationCompte;
use App\Validator\NomUtilisateur;
use App\Validator\NouveauMotDePasse;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\QueryParameter;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use App\Repository\UserRepository;
use App\Security\HacheurMotDePasse;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\HasLifecycleCallbacks]
#[Assert\GroupSequenceProvider(provider: GroupesValidationCompte::class)]
#[UniqueEntity(fields: ['email'], message: "Cette adresse email est déjà utilisée.", groups: [GroupesValidationCompte::ADRESSE_UNIQUE])]
#[UniqueEntity(fields: ['login'], message: "Ce nom d'utilisateur est déjà utilisé.")]
// Pour la version précédente, dont le renvoi du lien, ouvert aux visiteurs, cherche les comptes par leur adresse en attente
#[ORM\Index(columns: ['pending_email'])]
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ApiResource(
    paginationClientItemsPerPage: true,
    paginationItemsPerPage: 20,
    operations: [
        new GetCollection(
            normalizationContext: ['groups' => ['user:read']],
            security: "is_granted('ADMIN_EMAIL_VALIDE')",
            parameters: [
                'id' => new QueryParameter(filter: new ExactFilter(), nativeType: new BuiltinType(TypeIdentifier::INT)),
                'login' => new QueryParameter(filter: new PartialSearchFilter()),
                'email' => new QueryParameter(filter: new PartialSearchFilter()),
                'roles' => new QueryParameter(filter: new PartialSearchFilter()),
                // Sans liste, le tri accepterait tout champ, mot de passe compris
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['id', 'login', 'email', 'roles', 'lastLogin']),
            ]
        ),
        new Get(
            normalizationContext: ['groups' => ['user:read']],
            security: "is_granted('ROLE_USER')"
        ),
        new Post(
            denormalizationContext: ['groups' => ['user:write']],
            normalizationContext: ['groups' => ['user:read']],
            validationContext: ['groups' => ['Default', 'user:create']],
            processor: UserProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                description: 'Inscription. Au plus 5 comptes créés par heure depuis une même IP (en IPv6, un même réseau /64) : au-delà, 429 avec `Retry-After`, aucun compte créé ; une inscription refusée par la validation (422) ne compte pas. Une adresse reçoit au plus 3 liens de vérification, puis un toutes les 20 minutes, tous comptes confondus, et le site en envoie au plus 5, puis un toutes les 12 minutes : au-delà, même réponse, sans email.'
            )
        ),
        new Patch(
            input: ModificationCompteInput::class,
            // Sinon un champ du mauvais type dans un input répond 400, au lieu de 422 avec sa violation
            collectDenormalizationErrors: true,
            denormalizationContext: ['groups' => []],
            normalizationContext: ['groups' => ['user:read']],
            security: "is_granted('ADMIN_EMAIL_VALIDE') or object == user",
            securityMessage: "Seul un administrateur ou l'utilisateur propriétaire de ce compte peut le modifier.",
            processor: UserProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                description: 'Le propriétaire enregistre au plus 5 changements de son mot de passe, de son login ou de son email (nouvelle adresse ou retrait) par heure, un enregistrement comptant pour un, avec ceux de `/users/mot-de-passe-fuite` : au-delà, 429 de `type` `trop-de-modifications`, avec `Retry-After`, rien n\'est enregistré. Un refus de la validation ne compte pas ; un administrateur sur le compte d\'un autre n\'est pas limité.'
            )
        ),
        new Delete(
            // Son propre compte se supprime avec le mot de passe actuel, par /users/{id}/suppression
            security: "is_granted('ADMIN_EMAIL_VALIDE') and object != user",
            securityMessage: "Pour supprimer votre propre compte, passez par votre profil. Seul un administrateur peut supprimer le compte d'un autre.",
            processor: UserDeleteProcessor::class
        ),
        new Post(
            uriTemplate: '/users/{id}/suppression',
            // Un corps n'a pas de sens défini sur DELETE (RFC 9110, 9.3.5) : le mot de passe passe par un POST
            input: SuppressionCompteInput::class,
            output: false,
            read: true,
            status: 204,
            denormalizationContext: ['groups' => ['user:suppression']],
            security: 'object == user',
            securityMessage: "Seul l'utilisateur propriétaire de ce compte peut le supprimer ici.",
            processor: SuppressionCompteProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Suppression de son propre compte, avec son mot de passe actuel.',
                description: 'Reçoit `currentPassword`. Réponse : 204, sans contenu. Mot de passe actuel vide ou faux : 422, rien n\'est supprimé ; chaque essai compte dans la limite des tentatives de connexion (429 au-delà).'
            )
        ),
        new Post(
            uriTemplate: '/users/{id}/annulation-adresse',
            input: false,
            output: false,
            read: true,
            status: 204,
            security: 'object == user',
            securityMessage: "Seul l'utilisateur propriétaire de ce compte peut annuler son adresse en attente.",
            processor: AnnulationAdresseProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Annule l\'adresse en attente de son propre compte.',
                description: 'Sans corps ni mot de passe actuel. Réponse : 204, sans contenu, même sans adresse en attente ; le lien envoyé à l\'adresse annulée ne la valide plus.'
            )
        ),
        new Post(
            uriTemplate: '/users/forgot-password',
            input: ForgotPasswordInput::class,
            output: false,
            denormalizationContext: ['groups' => ['user:forgot']],
            processor: ForgotPasswordProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Demande de réinitialisation de mot de passe.',
                description: 'Reçoit l\'e-mail du front, cherche l\'utilisateur, génère un token et envoie l\'e-mail de récupération. Une seule demande toutes les 20 minutes par compte : au-delà, même réponse, sans e-mail. Au plus une demande d\'un coup pour tout le site, puis une toutes les 15 minutes, adresses sans compte comprises : au-delà, 429 avec `Retry-After`, sans e-mail. Une adresse refusée par la validation (422) ne compte pas. Réponse : 204, sans contenu.'
            )
        ),
        new Post(
            uriTemplate: '/users/reset-password',
            input: ResetPasswordInput::class,
            output: false,
            denormalizationContext: ['groups' => ['user:reset_password']],
            processor: ResetPasswordProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Valide le changement de mot de passe via le token.',
                description: 'Reçoit le token et le nouveau mot de passe, vérifie la validité, et met à jour l\'utilisateur. Réponse : 204, sans contenu.'
            )
        ),
        new Post(
            uriTemplate: '/users/reset-password/verification',
            input: LienMotDePasseInput::class,
            output: false,
            denormalizationContext: ['groups' => ['user:lien_mot_de_passe']],
            processor: LienMotDePasseProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Vérifie un lien de mot de passe oublié, sans l\'utiliser.',
                description: 'Reçoit le token du lien. Réponse : 204, sans contenu, si le lien est valable ; 400 sinon, qu\'il ait expiré ou qu\'il soit inconnu.'
            )
        ),
        new Post(
            uriTemplate: '/users/mot-de-passe-fuite',
            input: MotDePasseFuiteInput::class,
            output: false,
            denormalizationContext: ['groups' => ['user:mot_de_passe_fuite']],
            processor: MotDePasseFuiteProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Nouveau mot de passe imposé à la connexion, quand l\'actuel figure dans une fuite connue.',
                description: 'Sans session : reçoit `login`, `currentPassword` et `password`. Réponse : 204, sans contenu ; le site se connecte ensuite avec le nouveau mot de passe. Identifiants faux ou compte désactivé : 401 ; nouveau mot de passe refusé ou identique à l\'actuel : 422 ; chaque essai compte dans la limite des tentatives de connexion (429 au-delà). Le changement compte dans la limite de 5 changements du compte par heure, commune avec le profil : au-delà, 429 de `type` `trop-de-modifications`, avec `Retry-After`, sans enregistrement ni email.'
            )
        ),
        new Post(
            uriTemplate: '/users/resend-verification',
            input: false,
            output: false,
            status: 204,
            security: "is_granted('ROLE_USER')",
            processor: ResendVerificationProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Renvoie le lien de vérification de l\'adresse en attente de son propre compte.',
                description: 'Connecté, sans corps (un corps reçu est ignoré). Réponse : 204, sans contenu, même sans adresse en attente ou quand elle est déjà l\'email d\'un autre compte (aucun lien ne part alors, mais les limites ci-dessous comptent cette demande comme pour une autre adresse). Au plus 3 liens par adresse, puis un toutes les 20 minutes, tous comptes confondus : au-delà, 429 de `type` `lien-deja-envoye`, avec `Retry-After`, sans email. Au plus 5 liens pour tout le site, puis un toutes les 12 minutes : au-delà, 429 de `type` `trop-de-liens`, avec `Retry-After`, sans email.'
            )
        ),
        new Post(
            uriTemplate: '/users/verify',
            name: UserVerificationProcessor::ROUTE,
            input: false,
            // Appel anonyme avec un lien réutilisable : la réponse ne dit rien du compte
            output: false,
            processor: UserVerificationProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Valide l\'email d\'un utilisateur via le lien signé reçu par mail',
                description: 'Reçoit les paramètres du lien du mail (_expiration, expires, id, signature, token), dans un corps JSON, ou dans l\'URL sans corps. Réponse : 204, sans contenu. Le lien d\'une adresse en attente en fait l\'email du compte. Erreurs : 404 si le lien est invalide ou ne correspond plus à l\'adresse à valider du compte (compte sans adresse compris), 400 s\'il a expiré, 409 si l\'adresse en attente est déjà celle d\'un autre compte.'
            )
        )
    ]
)]
final class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    /** Compte qui reçoit les webtoons des comptes supprimés (créé par app:create-deleted-user). */
    public const DELETED_USER_LOGIN = 'Utilisateur supprimé';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['user:read:owner', 'webtoon:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 180, nullable: true, unique: true)]
    #[AdresseEmail]
    #[Groups(['user:read:owner', 'user:write'])]
    private ?string $email = null;

    // Pas unique : plusieurs comptes peuvent attendre la même adresse ; la première validée devient leur email (fiche 0015)
    #[ORM\Column(length: 180, nullable: true)]
    #[Groups(['user:read:owner'])]
    private ?string $pendingEmail = null;

    #[ORM\Column(type: 'json')]
    #[Groups(['user:read:owner'])]
    private ?array $roles = null;

    #[ORM\Column(length: 255)]
    private ?string $password = null;

    #[Assert\NotNull(message: "Le mot de passe est obligatoire.", groups: ['user:create'])]
    #[Assert\NotBlank(message: "Le mot de passe est obligatoire.", allowNull: true)]
    #[NouveauMotDePasse]
    #[Groups(['user:write'])]
    private ?string $plainPassword = null;

    #[ORM\Column(length: 255, unique: true)]
    #[Groups(['user:read', 'webtoon_user:read', 'user:write'])]
    #[NomUtilisateur]
    private ?string $login = null;

    #[ORM\Column(type: 'datetime_immutable')]
    #[Groups(['user:read'])]
    private ?\DateTimeInterface $created = null;

    #[ORM\Column(type: 'datetime_immutable')]
    #[Groups(['user:read:owner'])]
    private ?\DateTimeInterface $updated = null;

    /** Signe les cookies « se souvenir de moi » : le changer les annule tous. */
    #[ORM\Column(name: 'rememberToken', length: 64, nullable: true)]
    private ?string $rememberToken = null;

    #[ORM\Column(type: 'boolean', nullable: true, options: ['default' => true])]
    #[Groups(['user:read:owner'])]
    private ?bool $publish = true;

    #[ORM\Column(name: 'lastLogin', type: 'datetime_immutable', nullable: true)]
    #[Groups(['user:read:owner'])]
    private ?\DateTimeInterface $lastLogin = null;

    /**
     * @var Collection<int, Webtoon>
     */
    #[ORM\OneToMany(targetEntity: Webtoon::class, mappedBy: 'creator')]
    private Collection $createdWebtoons;

    /**
     * @var Collection<int, WebtoonUser>
     */
    #[ORM\OneToMany(mappedBy: 'reader', targetEntity: WebtoonUser::class, cascade: ['remove'], orphanRemoval: true)]
    private Collection $readWebtoons;

    public function __construct()
    {
        $this->createdWebtoons = new ArrayCollection();
        $this->readWebtoons = new ArrayCollection();

        $this->roles = ['ROLE_USER'];
        $this->created = new \DateTimeImmutable();
        $this->updated = new \DateTimeImmutable();
    }
    
    // Pas les suivis ni les webtoons en session, et le mot de passe en empreinte seulement, comme le recommande Symfony
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'login' => $this->login,
            'password' => null === $this->password ? null : hash('crc32c', $this->password),
            'roles' => $this->roles,
            'rememberToken' => null === $this->rememberToken ? null : hash('crc32c', $this->rememberToken),
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->id = $data['id'];
        $this->login = $data['login'];
        $this->password = $data['password'];
        $this->roles = $data['roles'];
        $this->rememberToken = $data['rememberToken'] ?? null;
    }

    // Contrôles par défaut de Symfony (mot de passe, login, rôles), plus rememberToken
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        $motDePasse = (string) $user->getPassword();
        if ($this->password !== $motDePasse && $this->password !== hash('crc32c', $motDePasse)) {
            return false;
        }

        $jeton = $user->getRememberToken();
        if ($this->rememberToken !== $jeton && $this->rememberToken !== (null === $jeton ? null : hash('crc32c', $jeton))) {
            return false;
        }

        $roles = $this->getRoles();
        $rolesRelus = $user->getRoles();
        sort($roles);
        sort($rolesRelus);

        return $this->login === $user->getUserIdentifier() && $roles === $rolesRelus;
    }

    #[ORM\PreUpdate] // modification de la date de modification à chaque update
    public function setUpdatedValue(): void
    {
        $this->updated = new \DateTimeImmutable();
    }

    /**
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->login;
    }
    
    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = self::adresseOuNull($email);

        return $this;
    }

    // Un champ vidé vaut « aucune adresse » : l'index unique refuserait sinon un second compte vide
    public static function adresseOuNull(?string $email): ?string
    {
        return null === $email || '' === trim($email) ? null : $email;
    }

    public function getPendingEmail(): ?string
    {
        return $this->pendingEmail;
    }

    public function setPendingEmail(?string $pendingEmail): static
    {
        $this->pendingEmail = $pendingEmail;

        return $this;
    }

    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    #[Groups(['user:read'])]
    public function getRole(): string
    {
        $roles = $this->getRoles();

        return match (true) {
            in_array('ROLE_ADMIN', $roles, true) => 'ROLE_ADMIN',
            in_array('ROLE_MODO', $roles, true) => 'ROLE_MODO',
            default => 'ROLE_USER',
        };
    }

    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    public function setPlainPassword(#[\SensitiveParameter] ?string $plainPassword): static
    {
        // Normalisé avant la validation : la longueur et la base des fuites portent sur le mot de passe enregistré
        $this->plainPassword = null === $plainPassword ? null : HacheurMotDePasse::normaliser($plainPassword);

        return $this;
    }

    public function getLogin(): ?string
    {
        return $this->login;
    }

    public function setLogin(string $login): static
    {
        $this->login = $login;

        return $this;
    }

    public function getCreated(): ?\DateTimeInterface
    {
        return $this->created;
    }

    public function setCreated(\DateTimeInterface $created): static
    {
        $this->created = $created;

        return $this;
    }

    public function getUpdated(): ?\DateTimeInterface
    {
        return $this->updated;
    }

    public function setUpdated(\DateTimeInterface $updated): static
    {
        $this->updated = $updated;

        return $this;
    }

    public function getRememberToken(): ?string
    {
        return $this->rememberToken;
    }

    public function setRememberToken(?string $rememberToken): static
    {
        $this->rememberToken = $rememberToken;

        return $this;
    }

    public function isPublish(): ?bool
    {
        return $this->publish;
    }

    public function setPublish(bool $publish): static
    {
        $this->publish = $publish;

        return $this;
    }

    #[Groups(['user:read:owner'])]
    public function isVerified(): bool
    {
        return null !== $this->email;
    }

    public function getLastLogin(): ?\DateTimeInterface
    {
        return $this->lastLogin;
    }

    public function setLastLogin(?\DateTimeInterface $lastLogin): static
    {
        $this->lastLogin = $lastLogin;

        return $this;
    }

    /**
     * @return Collection<int, Webtoon>
     */
    public function getCreatedWebtoons(): Collection
    {
        return $this->createdWebtoons;
    }

    public function addCreatedWebtoon(Webtoon $createdWebtoon): static
    {
        if (!$this->createdWebtoons->contains($createdWebtoon)) {
            $this->createdWebtoons->add($createdWebtoon);
            $createdWebtoon->setCreator($this);
        }

        return $this;
    }

    public function removeCreatedWebtoon(Webtoon $createdWebtoon): static
    {
        if ($this->createdWebtoons->removeElement($createdWebtoon)) {
            // set the owning side to null (unless already changed)
            if ($createdWebtoon->getCreator() === $this) {
                $createdWebtoon->setCreator(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, WebtoonUser>
     */
    public function getReadWebtoons(): Collection
    {
        return $this->readWebtoons;
    }

    public function addReadWebtoon(WebtoonUser $readWebtoon): static
    {
        if (!$this->readWebtoons->contains($readWebtoon)) {
            $this->readWebtoons->add($readWebtoon);
            $readWebtoon->setReader($this);
        }

        return $this;
    }

    public function removeReadWebtoon(WebtoonUser $readWebtoon): static
    {
        if ($this->readWebtoons->removeElement($readWebtoon)) {
            // set the owning side to null (unless already changed)
            if ($readWebtoon->getReader() === $this) {
                $readWebtoon->setReader(null);
            }
        }

        return $this;
    }
}
