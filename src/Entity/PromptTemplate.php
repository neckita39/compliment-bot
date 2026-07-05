<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PromptTemplateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Оверрайд промпта роли, заданный из Telegram-админки.
 * NULL в поле = используется дефолт из PromptBuilder.
 */
#[ORM\Entity(repositoryClass: PromptTemplateRepository::class)]
#[ORM\Table(name: 'prompt_templates')]
#[ORM\UniqueConstraint(name: 'uniq_prompt_templates_role', columns: ['role'])]
class PromptTemplate
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 50)]
    private string $role;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $persona = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $task = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $updatedAt = null;

    public function __construct(string $role)
    {
        $this->role = $role;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getPersona(): ?string
    {
        return $this->persona;
    }

    public function setPersona(?string $persona): self
    {
        $this->persona = $persona;
        $this->touch();

        return $this;
    }

    public function getTask(): ?string
    {
        return $this->task;
    }

    public function setTask(?string $task): self
    {
        $this->task = $task;
        $this->touch();

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function isEmpty(): bool
    {
        return $this->persona === null && $this->task === null;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTime();
    }
}
