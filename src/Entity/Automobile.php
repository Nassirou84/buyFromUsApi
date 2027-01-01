<?php

namespace App\Entity;

use App\Repository\AutomobileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity(repositoryClass: AutomobileRepository::class)]
class Automobile
{
    const AUTOMOBILE_TYPE_CAR = 'car';
    const AUTOMOBILE_TYPE_MOTORCYCLE = 'motorcycle';
    const AUTOMOBILE_TYPE_VAN = 'van';
    const AUTOMOBILE_TYPE_OTHER = 'other';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['product:read:details'])]
    #
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    #[Groups(['product:read:details'])]
    private ?string $automobileType = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    #[Groups(['product:read:details'])]
    private ?int $year = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product:read:details'])]
    private ?string $brand = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product:read:details'])]
    private ?string $model = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['product:read:details'])]
    private ?string $trim = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['product:read:details'])]
    private ?string $engyneType = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['product:read:details'])]
    private ?string $transmissionType = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['product:read:details'])]
    private ?string $bodyStyle = null;

    /** Optional picture of the vehicle (public bucket URL). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['product:read:details'])]
    private ?string $imageUrl = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAutomobileType(): ?string
    {
        return $this->automobileType;
    }

    public function setAutomobileType(string $automobileType): static
    {
        $this->automobileType = $automobileType;

        return $this;
    }

    public function getYear(): ?int
    {
        return $this->year;
    }

    public function setYear(?int $year): static
    {
        $this->year = $year;

        return $this;
    }

    public function getBrand(): ?string
    {
        return $this->brand;
    }

    public function setBrand(string $brand): static
    {
        $this->brand = $brand;

        return $this;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function setModel(string $model): static
    {
        $this->model = $model;

        return $this;
    }

    public function getTrim(): ?string
    {
        return $this->trim;
    }

    public function setTrim(?string $trim): static
    {
        $this->trim = $trim;

        return $this;
    }

    public function getEngyneType(): ?string
    {
        return $this->engyneType;
    }

    public function setEngyneType(?string $engyneType): static
    {
        $this->engyneType = $engyneType;

        return $this;
    }

    public function getTransmissionType(): ?string
    {
        return $this->transmissionType;
    }

    public function setTransmissionType(?string $transmissionType): static
    {
        $this->transmissionType = $transmissionType;

        return $this;
    }

    public function getBodyStyle(): ?string
    {
        return $this->bodyStyle;
    }

    public function setBodyStyle(?string $bodyStyle): static
    {
        $this->bodyStyle = $bodyStyle;

        return $this;
    }

    public function getImageUrl(): ?string
    {
        return $this->imageUrl;
    }

    public function setImageUrl(?string $imageUrl): static
    {
        $this->imageUrl = $imageUrl;

        return $this;
    }
}