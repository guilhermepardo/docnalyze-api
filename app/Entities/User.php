<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Notifications\Notifiable;
use JsonSerializable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

#[ORM\Entity]
#[ORM\Table(name: 'users')]
#[ORM\HasLifecycleCallbacks]
class User implements AuthenticatableContract, CanResetPasswordContract, JsonSerializable, JWTSubject, MustVerifyEmailContract
{
    use HasUuid;
    use Notifiable;

    #[ORM\Column(name: 'first_name', type: 'string', length: 255)]
    private string $firstName;

    #[ORM\Column(name: 'last_name', type: 'string', length: 255)]
    private string $lastName;

    #[ORM\Column(type: 'string', length: 255, unique: true)]
    private string $email;

    /**
     * Null for accounts that only sign in with Google.
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $password;

    #[ORM\Column(name: 'remember_token', type: 'string', length: 255, nullable: true)]
    private ?string $rememberToken = null;

    /**
     * Google's stable account identifier (the ID token's "sub" claim).
     */
    #[ORM\Column(name: 'google_id', type: 'string', length: 255, unique: true, nullable: true)]
    private ?string $googleId = null;

    #[ORM\Column(name: 'email_verified_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $emailVerifiedAt = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    /**
     * @param  string|null  $password  An already-hashed password (use Hash::make()), or null for a Google-only account.
     */
    public function __construct(string $firstName, string $lastName, string $email, ?string $password)
    {
        $this->generateId();
        $this->firstName = $firstName;
        $this->lastName = $lastName;
        $this->email = $email;
        $this->password = $password;
    }

    /**
     * A passwordless account whose email Google has already verified. Call persist()/flush() to save.
     */
    public static function registerWithGoogle(string $googleId, string $firstName, string $lastName, string $email): self
    {
        $user = new self($firstName, $lastName, $email, null);
        $user->linkGoogleAccount($googleId);
        $user->markEmailAsVerified();

        return $user;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
        $this->updatedAt = $this->createdAt;
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new DateTimeImmutable;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): void
    {
        $this->firstName = $firstName;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): void
    {
        $this->lastName = $lastName;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * @param  string|null  $password  An already-hashed password, or null to remove password sign-in.
     */
    public function setPassword(?string $password): void
    {
        $this->password = $password;
    }

    public function hasPassword(): bool
    {
        return $this->password !== null;
    }

    public function getGoogleId(): ?string
    {
        return $this->googleId;
    }

    /**
     * Call flush() to persist.
     */
    public function linkGoogleAccount(string $googleId): void
    {
        $this->googleId = $googleId;
    }

    public function getEmailVerifiedAt(): ?DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->emailVerifiedAt !== null;
    }

    /**
     * Marks the email as verified; returns false when it already was. Call flush() to persist.
     */
    public function markEmailAsVerified(): bool
    {
        if ($this->hasVerifiedEmail()) {
            return false;
        }

        $this->emailVerifiedAt = new DateTimeImmutable;

        return true;
    }

    /**
     * Call flush() to persist.
     */
    public function markEmailAsUnverified(): bool
    {
        if (! $this->hasVerifiedEmail()) {
            return false;
        }

        $this->emailVerifiedAt = null;

        return true;
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmail);
    }

    public function getEmailForVerification(): string
    {
        return $this->email;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    /**
     * Empty for Google-only accounts; the hasher rejects an empty hash, so password login fails for them.
     */
    public function getAuthPassword(): string
    {
        return $this->password ?? '';
    }

    public function getRememberToken(): ?string
    {
        return $this->rememberToken;
    }

    public function setRememberToken($value): void
    {
        $this->rememberToken = $value;
    }

    public function getRememberTokenName(): string
    {
        return 'rememberToken';
    }

    public function getJWTIdentifier(): mixed
    {
        return $this->getAuthIdentifier();
    }

    /**
     * @return array<string, mixed>
     */
    public function getJWTCustomClaims(): array
    {
        return [];
    }

    public function getEmailForPasswordReset(): string
    {
        return $this->email;
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        // Implement once a password-reset notification exists.
    }

    /**
     * Notifications are routed by Laravel through this key; required by Notifiable.
     */
    public function getKey(): string
    {
        return $this->id;
    }

    /**
     * Public API representation (never exposes password/remember token).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'email' => $this->email,
            'email_verified_at' => $this->emailVerifiedAt?->format(DATE_ATOM),
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'updated_at' => $this->updatedAt->format(DATE_ATOM),
        ];
    }
}
