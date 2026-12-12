<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\Controller\CurrentlyLoginController;
use App\Controller\EditCurrentUserController;
use App\DataProvider\NonAdminUsersProvider;
use App\Filter\UserKeywordFilter;
use App\Repository\UserRepository;
use App\State\RegisterStateProcessor;
use DateTime;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Selectable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new Post(
            processor: RegisterStateProcessor::class,
            denormalizationContext: ['groups' => ['user:create']],
            validationContext: ['groups' => ['user:create']],
        ),
        new GetCollection(
            security: "is_granted('ROLE_ADMIN')",
            filters: [UserKeywordFilter::class, 'user.order_filter', 'user.date_filter'],
            provider: NonAdminUsersProvider::class,
            normalizationContext: ['groups' => ['user:admin:read', 'user:read']],
            denormalizationContext: ['groups' => ['user:admin:read', 'user:read']],
            paginationEnabled: true,
            paginationItemsPerPage: 10
        ),
        new Get(
            security: "is_granted('ROLE_ADMIN') or object == user",
            normalizationContext: ['groups' => ['user:admin:read', 'user:read']],
        ),
        new GetCollection(
            controller: CurrentlyLoginController::class,
            security: 'is_granted("ROLE_USER")',
            uriTemplate: '/authenticated',
        ),
        new GetCollection(
            routeName: 'app_change_password_validate',
            openapi: new Operation(
                summary: 'Validate password reset token',
                description: 'Validates the password reset token and returns a response indicating whether the token is valid or not.',
            ),
        ),
        new Post(
            security: 'is_granted("ROLE_USER")',
            controller: EditCurrentUserController::class,
            uriTemplate: '/edit-me',
            denormalizationContext: ['groups' => ['user:edit']],
        ),
        new Post(
            routeName: 'app_change_password_request',
            deserialize: false,
        ),
        new Post(
            routeName: 'app_change_password',
            deserialize: false,
        ),
        new Post(
            routeName: 'app_add_to_newsletter',
            deserialize: false,
        )
    ],
    denormalizationContext: ['groups' => ['user:create', 'user:edit']],
    normalizationContext: ['groups' => ['user:read', 'user:login:read', 'order:read']],
)]
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_EMAIL', fields: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{

    const ROLE_SUPER_ADMIN = 'ROLE_SUPER_ADMIN';
    const ROLE_ADMIN = 'ROLE_ADMIN';
    const ROLE_USER = 'ROLE_USER';
    const ROLE_MARKETING = 'ROLE_MARKETING';
    const ROLE_COURRIER = 'ROLE_COURRIER';
    const ROLE_ACCOUNTING = 'ROLE_ACCOUNTING';
    const ROLE_OPERATOR = 'ROLE_OPERATOR';
    const ROLE_DRIVER = 'ROLE_DRIVER';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['user:read', 'user:admin:read', 'order:read'])]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    // Checked on sign-up only (group user:create), so a profile edit still saves for an older account whose
    // address is malformed. Paystack rejects addresses without a domain ending (`name@gmail`).
    #[ORM\Column(length: 180)]
    #[Groups(['user:create', 'user:login:read', 'user:admin:read'])]
    #[Assert\NotBlank(groups: ['user:create'])]
    #[Assert\Email(mode: Assert\Email::VALIDATION_MODE_HTML5, groups: ['user:create'])]
    #[Assert\Length(max: 180, groups: ['user:create'])]
    private ?string $email = null;

    /**
     * @var list<string> The user roles
     */
    #[ORM\Column]
    #[Groups(['user:login:read'])]
    private array $roles = [];

    /**
     * @var string The hashed password
     */
    #[ORM\Column(nullable: true)]
    #[Groups(['user:create'])]
    private ?string $password = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $registrationToken = null;

    #[ORM\Column(nullable: true)]
    private ?DateTime $registrationTokenCreatedAt = null;

    #[ORM\Column(length: 255)]
    #[Groups(['user:create', 'user:read', 'user:admin:read', 'order:read', 'product_return:read'])]
    private ?string $firstName = null;

    #[ORM\Column(length: 255)]
    #[Groups(['user:create', 'user:read', 'user:admin:read', 'order:read', 'product_return:read'])]
    private ?string $lastName = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['user:read', 'user:admin:read'])]
    private ?DateTimeImmutable $createdAt = null;

    #[Groups(['user:read', 'user:edit', 'user:admin:read', 'order:read'])]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $phone = null;

    #[Groups(['user:read', 'user:edit'])]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $what3words = null;

    #[Groups(['user:read', 'user:edit'])]
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $street = null;

    #[Groups(['user:read', 'user:edit'])]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $city = null;

    #[Groups(['user:read', 'user:edit'])]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $state = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['user:read', 'user:edit'])]
    private ?string $country = null;

    #[Groups(['user:login:read'])]
    #[ORM\Column(nullable: true)]
    private ?DateTime $lastLoginAt = null;

    /**
     * @var Collection<int, Order>&Selectable<int, Order>
     */
    #[ORM\OneToMany(targetEntity: Order::class, mappedBy: 'customer')]
    private Collection $orders;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $googleId = null;

    /**
     * @var Collection<int, Wishlist>
     */
    #[ORM\OneToMany(targetEntity: Wishlist::class, mappedBy: 'user', orphanRemoval: true)]
    private Collection $wishlists;

    /**
     * @var Collection<int, ShoppingRequest>
     */
    #[ORM\OneToMany(targetEntity: ShoppingRequest::class, mappedBy: 'customer')]
    private Collection $shoppingRequests;

    #[ORM\OneToOne(mappedBy: 'user', cascade: ['persist', 'remove'])]
    private ?Basket $basket = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['user:login:read', 'user:edit', 'user:admin:read'])]
    private ?array $addresses = [];

    #[ORM\Column(nullable: true)]
    #[Groups(['user:login:read', 'user:edit'])]
    private ?bool $twoFactor = null;

    #[ORM\Column(length: 10, nullable: true)]
    #[Groups(['user:login:read', 'user:edit'])]
    private ?string $twoFactorContactMethod = null;

    /**
     * Hash (password_hash) of the account recovery PIN the customer gives support when they
     * have lost every trusted device. Never serialized; set and checked by RecoveryPinService.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $recoveryPinHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $recoveryPinSetAt = null;

    /**
     * @var Collection<int, TrustedDevice>
     */
    #[ORM\OneToMany(targetEntity: TrustedDevice::class, mappedBy: 'user')]
    #[Groups(['user:login:read'])]
    private Collection $trustedDevices;

    /**
     * @var Collection<int, PromoCode>
     */
    #[ORM\OneToMany(targetEntity: PromoCode::class, mappedBy: 'user')]
    private Collection $promoCodes;

    #[ORM\Column(nullable: true)]
    private ?bool $isGrantedAccess = null;

    /**
     * @var Collection<int, AssignDelivery>
     */
    #[ORM\OneToMany(targetEntity: AssignDelivery::class, mappedBy: 'driver')]
    private Collection $assignDeliveries;

    /**
     * @var Collection<int, PaymentMethod>
     */
    #[ORM\OneToMany(targetEntity: PaymentMethod::class, mappedBy: 'customer', orphanRemoval: true)]
    private Collection $paymentMethods;

    #[ORM\Column(nullable: true)]
    #[Groups(['user:login:read', 'user:admin:read'])]
    private ?int $creditBalance = null;

    #[ORM\OneToOne(mappedBy: 'user', cascade: ['persist', 'remove'])]
    #[Groups(['user:read', 'user:login:read'])]
    private ?UserProfile $userProfile = null;

    public function __construct()
    {
        $this->country = 'CIV';
        $this->orders = new ArrayCollection();
        $this->wishlists = new ArrayCollection();
        $this->shoppingRequests = new ArrayCollection();
        $this->twoFactor = false;
        $this->createdAt = new DateTimeImmutable();
        $this->twoFactorContactMethod = 'email';
        $this->trustedDevices = new ArrayCollection();
        $this->promoCodes = new ArrayCollection();
        $this->assignDeliveries = new ArrayCollection();
        $this->paymentMethods = new ArrayCollection();
        $this->creditBalance = 0;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Ensure the session doesn't contain actual password hashes by CRC32C-hashing them, as supported since Symfony 7.3.
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0" . self::class . "\0password"] = hash('crc32c', $this->password);

        return $data;
    }

    public function getRegistrationToken(): ?string
    {
        return $this->registrationToken;
    }

    public function setRegistrationToken(?string $registrationToken): static
    {
        $this->registrationToken = $registrationToken;

        return $this;
    }

    public function getRegistrationTokenCreatedAt(): ?DateTime
    {
        return $this->registrationTokenCreatedAt;
    }

    public function setRegistrationTokenCreatedAt(?DateTime $registrationTokenCreatedAt): static
    {
        $this->registrationTokenCreatedAt = $registrationTokenCreatedAt;

        return $this;
    }

    public function getFirstName(): ?string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): static
    {
        $this->firstName = $firstName;

        return $this;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): static
    {
        $this->lastName = $lastName;

        return $this;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): static
    {
        $this->phone = $phone;

        return $this;
    }

    public function getWhat3words(): ?string
    {
        return $this->what3words;
    }

    public function setWhat3words(?string $what3words): static
    {
        $this->what3words = $what3words;

        return $this;
    }

    public function getStreet(): ?string
    {
        return $this->street;
    }

    public function setStreet(?string $street): static
    {
        $this->street = $street;

        return $this;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function setCity(?string $city): static
    {
        $this->city = $city;

        return $this;
    }

    public function getState(): ?string
    {
        return $this->state;
    }

    public function setState(?string $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function getCountry(): ?string
    {
        return $this->country;
    }

    public function setCountry(?string $country): static
    {
        $this->country = $country;

        return $this;
    }

    public function getLastLoginAt(): ?DateTime
    {
        return $this->lastLoginAt;
    }

    public function setLastLoginAt(?DateTime $lastLoginAt): static
    {
        $this->lastLoginAt = $lastLoginAt;

        return $this;
    }

    /**
     * @return Collection<int, Order>
     */
    public function getOrders(): Collection
    {
        return $this->orders;
    }

    public function addOrder(Order $order): static
    {
        if (!$this->orders->contains($order)) {
            $this->orders->add($order);
            $order->setCustomer($this);
        }

        return $this;
    }

    public function removeOrder(Order $order): static
    {
        if ($this->orders->removeElement($order)) {
            // set the owning side to null (unless already changed)
            if ($order->getCustomer() === $this) {
                $order->setCustomer(null);
            }
        }

        return $this;
    }

    /**
     * Total number of orders placed by this user.
     */
    #[Groups(['user:admin:read', 'user:read'])]
    public function getOrdersCount(): int
    {
        return $this->orders->matching(Criteria::create())->count();
    }

    /**
     * Number of orders placed by this user during the last 7 days.
     */
    #[Groups(['user:admin:read', 'user:read'])]
    public function getLastSevenDaysOrdersCount(): int
    {
        $criteria = Criteria::create()
            ->where(Criteria::expr()->gte('createdAt', new DateTime('-7 days')));

        return $this->orders->matching($criteria)->count();
    }

    public function getGoogleId(): ?string
    {
        return $this->googleId;
    }

    public function setGoogleId(?string $googleId): static
    {
        $this->googleId = $googleId;

        return $this;
    }

    /**
     * @return Collection<int, Wishlist>
     */
    public function getWishlists(): Collection
    {
        return $this->wishlists;
    }

    public function addWishlist(Wishlist $wishlist): static
    {
        if (!$this->wishlists->contains($wishlist)) {
            $this->wishlists->add($wishlist);
            $wishlist->setUser($this);
        }

        return $this;
    }

    public function removeWishlist(Wishlist $wishlist): static
    {
        if ($this->wishlists->removeElement($wishlist)) {
            // set the owning side to null (unless already changed)
            if ($wishlist->getUser() === $this) {
                $wishlist->setUser(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, ShoppingRequest>
     */
    public function getShoppingRequests(): Collection
    {
        return $this->shoppingRequests;
    }

    public function addShoppingRequest(ShoppingRequest $shoppingRequest): static
    {
        if (!$this->shoppingRequests->contains($shoppingRequest)) {
            $this->shoppingRequests->add($shoppingRequest);
            $shoppingRequest->setCustomer($this);
        }

        return $this;
    }

    public function removeShoppingRequest(ShoppingRequest $shoppingRequest): static
    {
        if ($this->shoppingRequests->removeElement($shoppingRequest)) {
            // set the owning side to null (unless already changed)
            if ($shoppingRequest->getCustomer() === $this) {
                $shoppingRequest->setCustomer(null);
            }
        }

        return $this;
    }

    public function getBasket(): ?Basket
    {
        return $this->basket;
    }

    public function setBasket(Basket $basket): static
    {
        // set the owning side of the relation if necessary
        if ($basket->getUser() !== $this) {
            $basket->setUser($this);
        }

        $this->basket = $basket;

        return $this;
    }

    #[Groups(['user:read', 'user:admin:read', 'order:read'])]
    public function getFullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName);
    }

    public function getAddresses(): ?array
    {
        return $this->addresses;
    }

    public function setAddresses(?array $addresses): static
    {
        $this->addresses = $addresses;

        return $this;
    }

    #[Groups(['user:login:read', 'user:edit'])]
    public function getRecoveryPinHash(): ?string
    {
        return $this->recoveryPinHash;
    }

    public function setRecoveryPinHash(?string $recoveryPinHash): static
    {
        $this->recoveryPinHash = $recoveryPinHash;
        $this->recoveryPinSetAt = null === $recoveryPinHash ? null : new \DateTimeImmutable();

        return $this;
    }

    public function getRecoveryPinSetAt(): ?\DateTimeImmutable
    {
        return $this->recoveryPinSetAt;
    }

    /** Exposed as `recoveryPinSet` so clients know whether to suggest setting one. */
    #[Groups(['user:login:read'])]
    public function isRecoveryPinSet(): bool
    {
        return null !== $this->recoveryPinHash;
    }

    public function isTwoFactor(): ?bool
    {
        return $this->twoFactor;
    }

    public function setTwoFactor(?bool $twoFactor): static
    {
        $this->twoFactor = $twoFactor;

        return $this;
    }

    public function getTwoFactorContactMethod(): ?string
    {
        return $this->twoFactorContactMethod;
    }

    public function setTwoFactorContactMethod(?string $twoFactorContactMethod): static
    {
        $this->twoFactorContactMethod = $twoFactorContactMethod;

        return $this;
    }

    /**
     * @return Collection<int, TrustedDevice>
     */
    public function getTrustedDevices(): Collection
    {
        return $this->trustedDevices;
    }

    public function addTrustedDevice(TrustedDevice $trustedDevice): static
    {
        if (!$this->trustedDevices->contains($trustedDevice)) {
            $this->trustedDevices->add($trustedDevice);
            $trustedDevice->setUser($this);
        }

        return $this;
    }

    public function removeTrustedDevice(TrustedDevice $trustedDevice): static
    {
        if ($this->trustedDevices->removeElement($trustedDevice)) {
            // set the owning side to null (unless already changed)
            if ($trustedDevice->getUser() === $this) {
                $trustedDevice->setUser(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, PromoCode>
     */
    public function getPromoCodes(): Collection
    {
        return $this->promoCodes;
    }

    public function addPromoCode(PromoCode $promoCode): static
    {
        if (!$this->promoCodes->contains($promoCode)) {
            $this->promoCodes->add($promoCode);
            $promoCode->setUser($this);
        }

        return $this;
    }

    public function removePromoCode(PromoCode $promoCode): static
    {
        if ($this->promoCodes->removeElement($promoCode)) {
            // set the owning side to null (unless already changed)
            if ($promoCode->getUser() === $this) {
                $promoCode->setUser(null);
            }
        }

        return $this;
    }

    public function isGrantedAccess(): ?bool
    {
        return $this->isGrantedAccess;
    }

    public function setIsGrantedAccess(?bool $isGrantedAccess): static
    {
        $this->isGrantedAccess = $isGrantedAccess;

        return $this;
    }

    /**
     * @return Collection<int, AssignDelivery>
     */
    public function getAssignDeliveries(): Collection
    {
        return $this->assignDeliveries;
    }

    public function addAssignDelivery(AssignDelivery $assignDelivery): static
    {
        if (!$this->assignDeliveries->contains($assignDelivery)) {
            $this->assignDeliveries->add($assignDelivery);
            $assignDelivery->setDriver($this);
        }

        return $this;
    }

    public function removeAssignDelivery(AssignDelivery $assignDelivery): static
    {
        if ($this->assignDeliveries->removeElement($assignDelivery)) {
            // set the owning side to null (unless already changed)
            if ($assignDelivery->getDriver() === $this) {
                $assignDelivery->setDriver(null);
            }
        }

        return $this;
    }

    public function countAssignDeliveries(): int
    {
        return $this->assignDeliveries->count();
    }

    public function countCompletedDeliveries(): int
    {
        return $this->assignDeliveries->filter(function (AssignDelivery $assignDelivery) {
            return $assignDelivery->isCompleted();
        })->count();
    }

    public function countPendingDeliveries(): int
    {
        return $this->assignDeliveries->filter(function (AssignDelivery $assignDelivery) {
            return !$assignDelivery->isCompleted();
        })->count();
    }

    /**
     * @return Collection<int, PaymentMethod>
     */
    public function getPaymentMethods(): Collection
    {
        return $this->paymentMethods;
    }

    public function addPaymentMethod(PaymentMethod $paymentMethod): static
    {
        if (!$this->paymentMethods->contains($paymentMethod)) {
            $this->paymentMethods->add($paymentMethod);
            $paymentMethod->setCustomer($this);
        }

        return $this;
    }

    public function removePaymentMethod(PaymentMethod $paymentMethod): static
    {
        if ($this->paymentMethods->removeElement($paymentMethod)) {
            // set the owning side to null (unless already changed)
            if ($paymentMethod->getCustomer() === $this) {
                $paymentMethod->setCustomer(null);
            }
        }

        return $this;
    }

    public function getCreditBalance(): ?int
    {
        return $this->creditBalance;
    }

    public function setCreditBalance(?int $creditBalance): static
    {
        $this->creditBalance = $creditBalance;

        return $this;
    }

    public function getUserProfile(): ?UserProfile
    {
        return $this->userProfile;
    }

    public function setUserProfile(UserProfile $userProfile): static
    {
        // set the owning side of the relation if necessary
        if ($userProfile->getUser() !== $this) {
            $userProfile->setUser($this);
        }

        $this->userProfile = $userProfile;

        return $this;
    }
}