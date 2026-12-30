<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Doctrine\Orm\Filter\IriFilter;
use App\State\WebtoonUserCreateProcessor;
use App\State\WebtoonUserCreateProvider;
use App\Repository\WebtoonUserRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: WebtoonUserRepository::class)]
#[ORM\UniqueConstraint(name: 'suivi_unique', columns: ['user_id', 'webtoon_id'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(
    fields: ['reader', 'webtoon'],
    message: 'Vous suivez déjà ce webtoon.',
    errorPath: 'webtoon'
)]
#[Assert\Expression(
    'this.isFollowing()',
    message: 'Un suivi doit avoir une note, un état ou un chapitre : supprimez-le plutôt que de le vider.'
)]
#[ApiResource(
    operations: [
        new GetCollection(
            security: "is_granted('MODO_EMAIL_VALIDE')",
            parameters: [
                'reader' => new QueryParameter(filter: new IriFilter()),
                'webtoon' => new QueryParameter(filter: new IriFilter()),
            ]
        ),
        new Get(
            security: "object.getReader() == user or is_granted('MODO_EMAIL_VALIDE')",
            securityMessage: "Ce suivi ne vous appartient pas."
        ),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('WEBTOON_VIEW', object.getWebtoon())",
            securityPostDenormalizeMessage: "Webtoon introuvable.",
            denormalizationContext: ['groups' => ['webtoon_user:write', 'webtoon_user:create']],
            normalizationContext: ['groups' => ['webtoon:read'], 'skip_null_values' => false],
            read: true,
            provider: WebtoonUserCreateProvider::class,
            processor: WebtoonUserCreateProcessor::class
        ),
        new Patch(
            security: "object.getReader() == user",
            securityMessage: "Ce suivi ne vous appartient pas.",
            denormalizationContext: ['groups' => ['webtoon_user:write']]
        ),
        new Delete(
            security: "object.getReader() == user",
            securityMessage: "Ce suivi ne vous appartient pas."
        ),
    ],
    // Sinon un chapitre à virgule répond 400, comme une demande mal construite, au lieu de 422 avec sa violation
    collectDenormalizationErrors: true,
    normalizationContext: ['groups' => ['webtoon_user:read', 'webtoon:read'], 'skip_null_values' => false]
)]
final class WebtoonUser
{
    public const STATES = ['reading', 'pause', 'break', 'completed'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['webtoon:read', 'webtoon_user:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'readWebtoons')]
    #[ORM\JoinColumn(name: 'user_id', nullable: false)]
    #[Groups(['webtoon_user:read'])]
    private ?User $reader = null;

    #[ORM\ManyToOne(inversedBy: 'readers')]
    #[ORM\JoinColumn(name: 'webtoon_id', nullable: false)]
    #[Groups(['webtoon_user:read', 'webtoon_user:create'])]
    private ?Webtoon $webtoon = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['webtoon:read', 'webtoon_user:read', 'webtoon_user:write'])]
    private ?float $rate = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['webtoon:read', 'webtoon_user:read', 'webtoon_user:write'])]
    private ?string $state = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['webtoon:read', 'webtoon_user:read', 'webtoon_user:write'])]
    private ?int $bookmark = null;

    // Dernière création ou modification du suivi (tri « Modification » de la bibliothèque) : posée par le constructeur,
    // et non par un PrePersist qui écraserait la date fixée par une factory de test, puis par onPreUpdate() ; null pour
    // un suivi antérieur à ce champ
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updated = null;

    public function __construct()
    {
        $this->updated = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReader(): ?User
    {
        return $this->reader;
    }

    public function setReader(?User $reader): static
    {
        $this->reader = $reader;

        return $this;
    }

    public function getWebtoon(): ?Webtoon
    {
        return $this->webtoon;
    }

    public function setWebtoon(?Webtoon $webtoon): static
    {
        $this->webtoon = $webtoon;

        return $this;
    }

    public function getRate(): ?float
    {
        return $this->rate;
    }

    public function setRate(?float $rate): static
    {
        $this->rate = $rate;

        return $this;
    }

    public function getState(): ?string
    {
        return $this->state;
    }

    public function setState(?string $state): static
    {
        $this->state = '' === $state ? null : $state;

        return $this;
    }

    public function getBookmark(): ?int
    {
        return $this->bookmark;
    }

    public function setBookmark(?int $bookmark): static
    {
        $this->bookmark = $bookmark;

        return $this;
    }

    public function getUpdated(): ?\DateTimeImmutable
    {
        return $this->updated;
    }

    public function setUpdated(?\DateTimeImmutable $updated): static
    {
        $this->updated = $updated;

        return $this;
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updated = new \DateTimeImmutable();
    }

    public function isFollowing(): bool
    {
        return null !== $this->rate || null !== $this->state || (null !== $this->bookmark && 0 !== $this->bookmark);
    }
}
