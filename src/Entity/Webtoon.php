<?php

namespace App\Entity;

use App\State\WebtoonProvider;
use App\State\BlocageCouvertureProcessor;
use App\State\DeblocageCouvertureProcessor;
use App\State\HomonymesProvider;
use App\State\WebtoonCoverProcessor;
use App\State\WebtoonProcessor;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\QueryParameter;
use App\Repository\WebtoonRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

#[ORM\Entity(repositoryClass: WebtoonRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[Vich\Uploadable]
#[ApiResource(
    operations: [
        new GetCollection(
            normalizationContext: ['groups' => ['webtoon:read']],
            provider: WebtoonProvider::class,
            paginationItemsPerPage: 20,
            paginationClientItemsPerPage: true,
            paginationMaximumItemsPerPage: 100,
            // L'extension lit toute la bibliothèque d'un coup (pagination=false). Limite : accepté dans tous les modes, et
            // lève le plafond de 100 par page
            paginationClientEnabled: true,
            parameters: [
                'mode' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => WebtoonProvider::MODES],
                    required: true,
                    description: 'Liste demandée : bibliotheque (suivis et webtoons dépubliés créés), catalogue et search (publiés), ext (comme bibliotheque, pour l\'extension), admin (tous ; modérateurs dont l\'email est validé seulement, 403 sinon).',
                    security: "mode != 'admin' or is_granted('MODO_EMAIL_VALIDE')",
                    securityMessage: "L'administration est réservée aux modérateurs dont l'email est validé."
                ),
                'title' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Partie du titre principal ou d\'un titre secondaire ; vide, ignoré.',
                    constraints: [new Assert\Type('string')]
                ),
                'status' => new QueryParameter(
                    schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => WebtoonUser::STATES]],
                    description: 'Bibliothèque, catalogue et recherche : seulement les webtoons dont le suivi a l\'un de ces états.',
                    constraints: [new Assert\Type('array'), new Assert\All([new Assert\Choice(choices: WebtoonUser::STATES)])]
                ),
                'exclude_status' => new QueryParameter(
                    schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => WebtoonUser::STATES]],
                    description: 'Bibliothèque, catalogue et recherche : retire les webtoons dont le suivi a l\'un de ces états (un webtoon sans état reste).',
                    constraints: [new Assert\Type('array'), new Assert\All([new Assert\Choice(choices: WebtoonUser::STATES)])]
                ),
                'statusWebtoon' => new QueryParameter(schema: ['type' => 'string', 'enum' => self::STATUSES], description: 'Seulement les webtoons en cours ou terminés.'),
                // Vide, ignoré : l'administration envoie id= pour un champ de recherche fait d'espaces
                'id' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Seulement ce webtoon, s\'il fait partie de la liste demandée ; vide, ignoré.',
                    nativeType: new BuiltinType(TypeIdentifier::INT),
                    castToNativeType: true,
                    constraints: [new Assert\AtLeastOneOf([new Assert\Blank(), new Assert\Type('integer')])]
                ),
                'publish' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'Administration seulement : false ne garde que les webtoons dépubliés ; ignoré dans les autres modes.',
                    nativeType: new BuiltinType(TypeIdentifier::BOOL),
                    castToNativeType: true,
                    default: true
                ),
                'sortBy' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => WebtoonProvider::SORTS],
                    description: 'Tri ; user_updated (dernière modification du suivi) ne vaut que pour bibliotheque et ext, ailleurs il trie comme added.',
                    default: 'added'
                ),
                'sortOrder' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['asc', 'desc', 'ASC', 'DESC']], description: 'Sens du tri.', default: 'desc'),
            ]),
        new Get(
            normalizationContext: ['groups' => ['webtoon:read']],
            security: "is_granted('WEBTOON_VIEW', object)"),
        new Post(
            security: "is_granted('EMAIL_VALIDE')",
            securityMessage: "Validez votre adresse email pour créer un webtoon.",
            denormalizationContext: ['groups' => ['webtoon:write']],
            normalizationContext: ['groups' => ['webtoon:read']],
            // Un titre existant envoyé par IRI serait détaché de son webtoon par WebtoonProcessor
            securityPostDenormalize: "null === object.getTitle() or null === object.getTitle().getId() or object === object.getTitle().getWebtoon()",
            securityPostDenormalizeMessage: "Ce titre appartient à un autre webtoon.",
            processor: WebtoonProcessor::class),
        new Patch(denormalizationContext: ['groups' => ['webtoon:write']],
            normalizationContext: ['groups' => ['webtoon:read']],
            security: "is_granted('WEBTOON_EDIT', object)",
            securityMessage: "Impossible de modifier ce webtoon.",
            securityPostDenormalize: "null === object.getTitle() or null === object.getTitle().getId() or object === object.getTitle().getWebtoon()",
            securityPostDenormalizeMessage: "Ce titre appartient à un autre webtoon.",
            processor: WebtoonProcessor::class),
        new Delete(
            normalizationContext: ['groups' => ['webtoon:read']],
            security: "is_granted('WEBTOON_DELETE', object)",
            securityMessage: "Impossible de supprimer ce webtoon."),
        new Post(
            uriTemplate: '/webtoons/{id}/cover',
            status: 200,
            inputFormats: ['multipart' => ['multipart/form-data']],
            read: true,
            // Un POST ne répond pas 404 par défaut quand la ressource de l'URL n'existe pas : la sécurité répondrait 403
            throwOnNotFound: true,
            security: "is_granted('WEBTOON_EDIT', object)",
            securityMessage: "Impossible de modifier la couverture de ce webtoon.",
            denormalizationContext: ['groups' => ['webtoon:cover']],
            validationContext: ['groups' => ['webtoon:cover']],
            // Seulement le nom de la couverture : le webtoon complet exposerait ses suivis et toute donnée ajoutée plus tard
            normalizationContext: ['groups' => ['webtoon:cover:read']],
            processor: WebtoonCoverProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Upload de la couverture d\'un webtoon',
                description: 'Reçoit une image JPEG de 1 Mo au maximum (multipart/form-data, champ file), l\'enregistre sous un nouveau nom unique (l\'ancienne image est supprimée) et met à jour le champ image. Réponse : 200 avec seulement le nouveau nom, image. Erreurs : 401 si non connecté, 403 sans droit de modification, 404 si le webtoon n\'existe pas, 422 si le fichier est absent, n\'est pas un JPEG ou dépasse 1 Mo, ou si la couverture du webtoon est bloquée (413 par le serveur web au-delà d\'environ 1 Mio).',
                requestBody: new \ApiPlatform\OpenApi\Model\RequestBody(
                    content: new \ArrayObject([
                        'multipart/form-data' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'file' => ['type' => 'string', 'format' => 'binary', 'description' => 'Image JPEG, 1 Mo au maximum'],
                                ],
                            ],
                        ],
                    ])
                )
            )),
        new Post(
            uriTemplate: '/webtoons/{id}/cover/blocage',
            status: 200,
            read: true,
            throwOnNotFound: true,
            deserialize: false,
            validate: false,
            security: "is_granted('MODO_EMAIL_VALIDE')",
            securityMessage: "Impossible de retirer la couverture de ce webtoon.",
            normalizationContext: ['groups' => ['webtoon:cover:blocage']],
            processor: BlocageCouvertureProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Retire et bloque la couverture d\'un webtoon',
                description: 'À la demande d\'un ayant droit : efface l\'image et refuse tout nouvel envoi. Sans corps. Réponse : 200 avec seulement coverBlockedAt, la date du premier blocage. Erreurs : 401 si non connecté, 403 sans droit de modérateur, 404 si le webtoon n\'existe pas, 500 si l\'image n\'a pas pu être effacée (rien n\'est alors enregistré).',
                requestBody: new \ApiPlatform\OpenApi\Model\RequestBody(content: new \ArrayObject())
            )),
        new Delete(
            uriTemplate: '/webtoons/{id}/cover/blocage',
            security: "is_granted('ADMIN_EMAIL_VALIDE')",
            securityMessage: "Impossible d'autoriser de nouveau une couverture pour ce webtoon.",
            processor: DeblocageCouvertureProcessor::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Autorise de nouveau une couverture pour un webtoon',
                description: 'Lève le blocage, sans rendre l\'ancienne image. Réponse : 204. Erreurs : 401 si non connecté, 403 sans droit d\'administrateur, 404 si le webtoon n\'existe pas.'
            )),
        new GetCollection(
            uriTemplate: '/webtoons/{id}/homonymes',
            uriVariables: ['id' => new Link(fromClass: self::class, identifiers: ['id'])],
            paginationEnabled: false,
            security: "is_granted('MODO_EMAIL_VALIDE')",
            normalizationContext: ['groups' => ['webtoon:homonyme']],
            provider: HomonymesProvider::class,
            openapi: new \ApiPlatform\OpenApi\Model\Operation(
                summary: 'Webtoons de même titre dont la couverture est à vérifier',
                description: 'Webtoons qui ont un titre en commun (principal ou secondaire) avec celui-ci : ceux dont la couverture est bloquée si la sienne ne l\'est pas, ceux dont elle ne l\'est pas si la sienne est bloquée.'
            ))
    ]
)]
final class Webtoon
{
    public const STATUSES = ['ongoing', 'completed'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['webtoon:read', 'webtoon:homonyme'])]
    private ?int $id = null;

    #[ORM\OneToOne(cascade: ['persist', 'remove'])]
    #[ORM\JoinColumn(name: 'main_title_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['webtoon:read', 'webtoon:write', 'webtoon:homonyme'])]
    #[Assert\NotNull(message: 'Le titre est obligatoire.')]
    #[Assert\Valid]
    private ?WebtoonTitle $title = null;

    /**
     * @var Collection<int, WebtoonTitle>
     */
    #[ORM\OneToMany(targetEntity: WebtoonTitle::class, mappedBy: 'webtoon', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[Groups(['webtoon:read'])]
    private Collection $secondaryTitles;

    #[ORM\ManyToOne(inversedBy: 'createdWebtoons')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false)]
    #[Groups(['webtoon:read'])]
    private ?User $creator = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['webtoon:read', 'webtoon:write'])]
    private ?string $status = null;

    #[ORM\Column(type: 'datetime_immutable')]
    #[Groups(['webtoon:read'])]
    private ?\DateTimeInterface $created = null;

    #[ORM\Column(type: 'datetime_immutable')]
    #[Groups(['webtoon:read'])]
    private ?\DateTimeInterface $updated = null;

    #[ORM\Column]
    #[Groups(['webtoon:read', 'webtoon:write:modo'])]
    private ?bool $publish = false;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['webtoon:read', 'webtoon:cover:read'])]
    private ?string $image = null;

    #[Vich\UploadableField(mapping: 'webtoon_covers', fileNameProperty: 'image')]
    #[Groups(['webtoon:cover'])]
    #[SerializedName('file')]
    #[Assert\NotNull(message: 'Le fichier est obligatoire.', groups: ['webtoon:cover'])]
    #[Assert\File(
        maxSize: '1M',
        mimeTypes: ['image/jpeg'],
        maxSizeMessage: 'L\'image ne doit pas dépasser 1 Mo.',
        mimeTypesMessage: 'L\'image doit être au format JPEG.',
        uploadIniSizeErrorMessage: 'L\'image ne doit pas dépasser 1 Mo.',
        groups: ['webtoon:cover'],
    )]
    private ?File $imageFile = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['webtoon:read', 'webtoon:cover:blocage'])]
    private ?\DateTimeImmutable $coverBlockedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $comment = null; // pas encore utilisé

    #[ORM\Column(name: 'lastVerification', type: Types::DATE_MUTABLE, nullable: true)]
    #[Groups(['webtoon:read'])]
    private ?\DateTimeInterface $lastVerification = null;

    #[ORM\Column(type: 'float', nullable: true)]
    #[Groups(['webtoon:read'])]
    private ?float $averageRating = null;

    #[ORM\Column(type: 'integer')]
    #[Groups(['webtoon:read'])]
    private int $readersCount = 0;
    /**
     * @var Collection<int, WebtoonUser>
     */
    #[ORM\OneToMany(targetEntity: WebtoonUser::class, mappedBy: 'webtoon', cascade: ['remove'], orphanRemoval: true)]
    private Collection $readers;

    #[Groups(['webtoon:read'])]
    private ?WebtoonUser $userProgress = null;

    public function __construct()
    {
        $this->readers = new ArrayCollection();
        $this->secondaryTitles = new ArrayCollection();

        $this->created = new \DateTimeImmutable();
        $this->updated = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?WebtoonTitle
    {
        return $this->title;
    }

    public function setTitle(?WebtoonTitle $title): static
    {
        $this->title = $title;

        return $this;
    }

    /**
     * @return Collection<int, WebtoonTitle>
     */
    public function getSecondaryTitles(): Collection
    {
        if ($this->title === null) {
            return $this->secondaryTitles;
        }

        return $this->secondaryTitles->filter(
            fn(WebtoonTitle $t) => $t->getId() !== $this->title->getId()
        );
    }

    public function addSecondaryTitle(WebtoonTitle $secondaryTitle): static
    {
        if (!$this->secondaryTitles->contains($secondaryTitle)) {
            $this->secondaryTitles->add($secondaryTitle);
            $secondaryTitle->setWebtoon($this);
        }

        return $this;
    }

    public function removeSecondaryTitle(WebtoonTitle $secondaryTitle): static
    {
        if ($this->secondaryTitles->removeElement($secondaryTitle)) {
            if ($secondaryTitle->getWebtoon() === $this) {
                $secondaryTitle->setWebtoon(null);
            }
        }

        return $this;
    }

    public function getCreator(): ?User
    {
        return $this->creator;
    }

    public function setCreator(?User $creator): static
    {
        $this->creator = $creator;

        return $this;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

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

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updated = new \DateTimeImmutable();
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

    public function getImage(): ?string
    {
        return $this->image;
    }

    public function setImage(?string $image): static
    {
        $this->image = $image;

        return $this;
    }

    public function getImageFile(): ?File
    {
        return $this->imageFile;
    }

    public function setImageFile(?File $imageFile = null): static
    {
        $this->imageFile = $imageFile;
        if (null !== $imageFile) {
            $this->updated = new \DateTimeImmutable();
        }

        return $this;
    }

    public function getCoverBlockedAt(): ?\DateTimeImmutable
    {
        return $this->coverBlockedAt;
    }

    public function setCoverBlockedAt(?\DateTimeImmutable $coverBlockedAt): static
    {
        $this->coverBlockedAt = $coverBlockedAt;

        return $this;
    }

    #[Assert\Callback(groups: ['webtoon:cover'])]
    public function refuserCouvertureBloquee(ExecutionContextInterface $context): void
    {
        if (null !== $this->coverBlockedAt) {
            $context->buildViolation('La couverture de ce webtoon a été retirée à la demande d\'un ayant droit. Aucune couverture ne peut être ajoutée.')
                ->atPath('imageFile')
                ->addViolation();
        }
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function setComment(?string $comment): static
    {
        $this->comment = $comment;

        return $this;
    }

    public function getLastVerification(): ?\DateTimeInterface
    {
        return $this->lastVerification;
    }

    public function setLastVerification(?\DateTimeInterface $lastVerification): static
    {
        $this->lastVerification = $lastVerification;

        return $this;
    }

    public function getAverageRating(): ?float
    {
        return $this->averageRating;
    }

    public function setAverageRating(?float $averageRating): static
    {
        $this->averageRating = $averageRating;

        return $this;
    }

    public function getReadersCount(): int
    {
        return $this->readersCount;
    }

    public function setReadersCount(int $readersCount): static
    {
        $this->readersCount = $readersCount;

        return $this;
    }

    /**
     * @return Collection<int, WebtoonUser>
     */
    public function getReaders(): Collection
    {
        return $this->readers;
    }

    public function addReader(WebtoonUser $reader): static
    {
        if (!$this->readers->contains($reader)) {
            $this->readers->add($reader);
            $reader->setWebtoon($this);
        }

        return $this;
    }

    public function removeReader(WebtoonUser $reader): static
    {
        if ($this->readers->removeElement($reader)) {
            if ($reader->getWebtoon() === $this) {
                $reader->setWebtoon(null);
            }
        }

        return $this;
    }
    
    public function getUserProgress(): ?WebtoonUser
    {
        return $this->userProgress;
    }

    public function setUserProgress(?WebtoonUser $userProgress): self
    {
        $this->userProgress = $userProgress;
        return $this;
    }

    /**
     * Droit de modification du créateur, hors administration (WebtoonVoter y ajoute les modérateurs)
     */
    public function isEditableByCreator(User $user): bool
    {
        // Les suivis, chargés par la dernière condition, ne sont lus que pour le créateur d'un webtoon dépublié :
        // WebtoonNormalizer appelle cette méthode pour chaque webtoon lu, listings compris
        return $this->creator?->getId() === $user->getId() && !$this->isPublish() && !$this->isFollowedByOtherThanCreator();
    }

    /**
     * Vrai si au moins un utilisateur autre que le créateur suit le webtoon :
     * un webtoonUser dont rate, state ou bookmark est renseigné.
     */
    public function isFollowedByOtherThanCreator(): bool
    {
        foreach ($this->readers as $reader) {
            if ($reader->getReader() !== $this->creator && $reader->isFollowing()) {
                return true;
            }
        }

        return false;
    }

    public function isFollowedBy(User $user): bool
    {
        foreach ($this->readers as $reader) {
            if ($reader->getReader()?->getId() === $user->getId() && $reader->isFollowing()) {
                return true;
            }
        }

        return false;
    }
}