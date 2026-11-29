<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\QueryParameter;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\Type\ObjectType;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\State\ParameterProvider\IriConverterParameterProvider;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use App\Repository\WebtoonTitleRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: WebtoonTitleRepository::class)]
#[ApiResource(
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_MODO')",
            parameters: [
                'id' => new QueryParameter(filter: new ExactFilter(), nativeType: new BuiltinType(TypeIdentifier::INT)),
                'title' => new QueryParameter(filter: new PartialSearchFilter()),
                // Même filtre de relation que dans WebtoonUser
                'webtoon' => new QueryParameter(filter: new ExactFilter(), provider: IriConverterParameterProvider::class, nativeType: new ObjectType(Webtoon::class)),
            ]
        ),
        new Get(security: "is_granted('WEBTOON_VIEW', object.getWebtoon())"),
        // Les titres suivent les droits du webtoon associé (WebtoonVoter)
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('WEBTOON_EDIT', object.getWebtoon())",
            securityPostDenormalizeMessage: "Impossible d'ajouter un titre à ce webtoon."
        ),
        new Patch(
            security: "is_granted('WEBTOON_EDIT', object.getWebtoon())",
            securityMessage: "Impossible de modifier ce titre.",
            // Si le titre est rattaché à un autre webtoon, il faut aussi le droit sur celui-ci
            securityPostDenormalize: "is_granted('WEBTOON_EDIT', object.getWebtoon())",
            securityPostDenormalizeMessage: "Impossible de modifier ce titre."
        ),
        new Delete(
            security: "is_granted('WEBTOON_EDIT', object.getWebtoon())",
            securityMessage: "Impossible de supprimer ce titre."
        ),
    ],
    normalizationContext: ['groups' => ['webtoon_title:read', 'webtoon:read']],
    denormalizationContext: ['groups' => ['webtoon_title:write']],
    forceEager: false
)]
class WebtoonTitle
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['webtoon:read', 'webtoon_title:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: "Le titre est obligatoire.")]
    // NotBlank et trim() ne voient pas les espaces Unicode (insécable, idéographique) : /u les compte dans \s
    #[Assert\Regex(pattern: '/\S/u', message: "Le titre est obligatoire.")]
    #[Assert\Length(max: 255, maxMessage: "Le titre ne peut pas dépasser 255 caractères.")]
    #[Groups(['webtoon:read', 'webtoon:write', 'webtoon_title:read', 'webtoon_title:write'])]
    private ?string $title = null;

    #[ORM\ManyToOne(inversedBy: 'secondaryTitles')]
    #[ORM\JoinColumn(name: 'webtoon_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Groups(['webtoon_title:read', 'webtoon_title:write'])]
    private ?Webtoon $webtoon = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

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
}