<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Suppression;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\FlagManager;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use Psr\Log\LoggerInterface;

/**
 * Pauses all workflows at once: nothing new starts, runs that started before go on.
 *
 * A pause can end by itself.
 *
 * The state isn't in the configuration, because consumers that run for hours have
 * to notice a change within seconds.
 */
class PauseSwitch implements EditorConfigProviderInterface
{
    public const FLAG = 'mageos_workflows_paused';
    /** Pauses that are over, newest first */
    private const FLAG_FORMER = 'mageos_workflows_pauses';
    private const MAX_FORMER = 100;
    private const REMEMBER_SECONDS = 5;

    /** @var array{paused?: bool, by?: string, at?: string, until?: string|null} */
    private array $state = [];

    private int $readAt = 0;

    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Author $author,
        private readonly TimezoneInterface $timezone,
        private readonly LoggerInterface $logger
    ) {
    }

    public function isPaused(): bool
    {
        return $this->isPausedByHand() || $this->isPausedInConfig();
    }

    /**
     * @return array{paused: bool, by: string|null, at: string|null, until: string|null} who changed it last and when,
     *     and when a pause ends by itself (ISO 8601)
     */
    public function getState(): array
    {
        $state = $this->read();

        return [
            'paused' => $this->isPaused(),
            'by' => Author::getLabel($state['by'] ?? null),
            'at' => $state['at'] ?? null,
            'until' => $this->isPausedByHand() ? $state['until'] ?? null : null,
        ];
    }

    /**
     * The last pauses
     *
     * @return array<int, array{from: string, to: string|null, by: string|null}> newest first, times are ISO 8601, "to"
     *     is null while it lasts
     */
    public function getPauses(): array
    {
        return array_map(
            static fn (array $pause): array => ['by' => Author::getLabel($pause['by'])] + $pause,
            $this->readPauses()
        );
    }

    /**
     * The pause something fell into, such as an order: nothing ran for it, although workflows are on now
     *
     * @param string $time in UTC
     * @return array{from: string, to: string|null, by: string|null}|null times are ISO 8601, "to" is null while it lasts
     */
    public function findPauseAt(string $time): ?array
    {
        $time = WorkflowLifecycle::isoDate($time);
        foreach ($this->getPauses() as $pause) {
            if ($pause['from'] <= $time && ($pause['to'] === null || $time <= $pause['to'])) {
                return $pause;
            }
        }
        return null;
    }

    /**
     * @param \DateTimeInterface|null $until when they start again by themselves
     * @throws LocalizedException when the configuration keeps them paused
     */
    public function setPaused(bool $isPaused, ?\DateTimeInterface $until = null): void
    {
        if (!$isPaused && $this->isPausedInConfig()) {
            throw new LocalizedException(__(
                'The workflows are paused by the setting "%1" on the server. Ask your developer to remove it there.',
                WorkflowSuppression::CONFIG_SUPPRESS_ALL
            ));
        }
        if ($this->isPausedByHand() !== $isPaused) {
            $now = WorkflowLifecycle::isoDate(gmdate('Y-m-d H:i:s'));
            // Also one that ended by itself
            if (!empty($this->read()['paused'])) {
                $this->flagManager->saveFlag(self::FLAG_FORMER, array_map(
                    static fn (array $pause): array => ['to' => $pause['to'] ?? $now] + $pause,
                    array_slice($this->readPauses(), 0, self::MAX_FORMER)
                ));
            }
            $this->state = [
                'paused' => $isPaused,
                'by' => $this->author->getName(),
                'at' => $now,
                'until' => $isPaused && $until !== null
                    ? WorkflowLifecycle::isoDate(gmdate('Y-m-d H:i:s', $until->getTimestamp()))
                    : null,
            ];
            $this->flagManager->saveFlag(self::FLAG, $this->state);
            $this->logger->warning(sprintf(
                'All workflows were %s by %s',
                $isPaused ? 'paused' : 'started again',
                $this->state['by']
            ));
        }
    }

    /**
     * "Anna paused all workflows on …", or null
     */
    public function getNotice(): ?string
    {
        if (!$this->isPaused()) {
            return null;
        }
        $state = $this->getState();
        if ($state['at'] === null || $this->isPausedInConfig()) {
            return (string) __('All workflows are paused. None starts until somebody starts them again.');
        }
        return (string) ($state['until'] === null
            ? __(
                '%2 paused all workflows on %1. None starts until somebody starts them again.',
                $this->formatTime($state['at']),
                $state['by']
            )
            : __(
                '%2 paused all workflows on %1. They start again on %3.',
                $this->formatTime($state['at']),
                $state['by'],
                $this->formatTime($state['until'])
            ));
    }

    /**
     * "Dec 24, 2026, 5:09 PM", in the time zone of the shop
     */
    public function formatTime(string $isoDate): string
    {
        return $this->timezone->formatDateTime(
            // formatDateTime() only knows UTC by its name, not as the "Z" of an ISO 8601 date
            (new \DateTime($isoDate))->setTimezone(new \DateTimeZone('UTC')),
            \IntlDateFormatter::MEDIUM
        );
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        $notice = $this->getNotice();

        return $notice === null ? [] : ['notices' => ['paused' => $notice]];
    }

    /**
     * @return array{paused?: bool, by?: string, at?: string, until?: string|null}
     */
    private function read(): array
    {
        if (time() - $this->readAt >= self::REMEMBER_SECONDS) {
            $this->state = (array) $this->flagManager->getFlagData(self::FLAG);
            $this->readAt = time();
        }
        return $this->state;
    }

    /**
     * @return array<int, array{from: string, to: string|null, by: string|null}> see getPauses()
     */
    private function readPauses(): array
    {
        $pauses = (array) $this->flagManager->getFlagData(self::FLAG_FORMER);
        $state = $this->read();
        if (!empty($state['paused']) && isset($state['at'])) {
            array_unshift($pauses, [
                'from' => $state['at'],
                'to' => $this->isPausedByHand() ? null : $state['until'] ?? null,
                'by' => $state['by'] ?? null,
            ]);
        }
        return $pauses;
    }

    private function isPausedByHand(): bool
    {
        $state = $this->read();

        return !empty($state['paused'])
            && (empty($state['until']) || time() < strtotime((string) $state['until']));
    }

    private function isPausedInConfig(): bool
    {
        return $this->scopeConfig->isSetFlag(WorkflowSuppression::CONFIG_SUPPRESS_ALL);
    }
}
