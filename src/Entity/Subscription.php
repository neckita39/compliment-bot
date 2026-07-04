<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SubscriptionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SubscriptionRepository::class)]
#[ORM\Table(name: 'subscriptions')]
#[ORM\Index(columns: ['telegram_chat_id'], name: 'idx_telegram_chat_id')]
#[ORM\Index(columns: ['is_active'], name: 'idx_is_active')]
class Subscription
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::BIGINT)]
    private ?string $telegramChatId = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $telegramUsername = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $telegramFirstName = null;

    #[ORM\Column]
    private bool $isActive = true;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $lastComplimentAt = null;

    #[ORM\Column(type: Types::TIME_MUTABLE)]
    private ?\DateTimeInterface $weekdayTime = null;

    #[ORM\Column(type: Types::TIME_MUTABLE)]
    private ?\DateTimeInterface $weekendTime = null;

    #[ORM\Column(length: 50)]
    private string $role = 'neutral';

    #[ORM\Column(type: Types::INTEGER)]
    private int $historyContextSize = 10;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $weekendEnabled = true;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $profileNotes = null;

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $birthday = null;

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $lastScheduledDate = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
        $this->weekdayTime = new \DateTime('10:25:00');
        $this->weekendTime = new \DateTime('10:25:00');
        $this->role = 'neutral';
        $this->historyContextSize = 10;
        $this->weekendEnabled = true;
        // Плановый отсчёт с завтрашнего дня: без этого catch-up пришлёт
        // «плановый» комплимент сразу после подписки, если время уже прошло
        $this->lastScheduledDate = new \DateTime('today', new \DateTimeZone('Europe/Moscow'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTelegramChatId(): ?string
    {
        return $this->telegramChatId;
    }

    public function setTelegramChatId(string $telegramChatId): static
    {
        $this->telegramChatId = $telegramChatId;

        return $this;
    }

    public function getTelegramUsername(): ?string
    {
        return $this->telegramUsername;
    }

    public function setTelegramUsername(?string $telegramUsername): static
    {
        $this->telegramUsername = $telegramUsername;

        return $this;
    }

    public function getTelegramFirstName(): ?string
    {
        return $this->telegramFirstName;
    }

    public function setTelegramFirstName(?string $telegramFirstName): static
    {
        $this->telegramFirstName = $telegramFirstName;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeInterface $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getLastComplimentAt(): ?\DateTimeInterface
    {
        return $this->lastComplimentAt;
    }

    public function setLastComplimentAt(?\DateTimeInterface $lastComplimentAt): static
    {
        $this->lastComplimentAt = $lastComplimentAt;

        return $this;
    }

    public function getWeekdayTime(): ?\DateTimeInterface
    {
        return $this->weekdayTime;
    }

    public function setWeekdayTime(\DateTimeInterface $weekdayTime): static
    {
        $this->weekdayTime = $weekdayTime;

        return $this;
    }

    public function getWeekendTime(): ?\DateTimeInterface
    {
        return $this->weekendTime;
    }

    public function setWeekendTime(\DateTimeInterface $weekendTime): static
    {
        $this->weekendTime = $weekendTime;

        return $this;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): static
    {
        $this->role = $role;

        return $this;
    }

    public function getHistoryContextSize(): int
    {
        return $this->historyContextSize;
    }

    public function setHistoryContextSize(int $historyContextSize): static
    {
        $this->historyContextSize = $historyContextSize;

        return $this;
    }

    public function isWeekendEnabled(): bool
    {
        return $this->weekendEnabled;
    }

    public function setWeekendEnabled(bool $weekendEnabled): static
    {
        $this->weekendEnabled = $weekendEnabled;

        return $this;
    }

    public function getProfileNotes(): ?string
    {
        return $this->profileNotes;
    }

    public function setProfileNotes(?string $profileNotes): static
    {
        $this->profileNotes = $profileNotes;

        return $this;
    }

    public function getBirthday(): ?\DateTimeInterface
    {
        return $this->birthday;
    }

    public function setBirthday(?\DateTimeInterface $birthday): static
    {
        $this->birthday = $birthday;

        return $this;
    }

    public function getLastScheduledDate(): ?\DateTimeInterface
    {
        return $this->lastScheduledDate;
    }

    public function setLastScheduledDate(?\DateTimeInterface $lastScheduledDate): static
    {
        $this->lastScheduledDate = $lastScheduledDate;

        return $this;
    }
}
