<?php

namespace MM\Aeris\Features;

use Closure;

final readonly class Feature
{
    /**
     * Describe an extension registered by a Laravel service provider.
     *
     * @param  string  $id  Stable, namespaced identifier.
     * @param  string  $title  Display name.
     * @param  array<int, Page>  $pages  Navigation and content pages.
     * @param  array<int, Card>  $cards  Content contributed to named slots.
     * @param  array<int, Form>  $forms  Styled form definitions.
     * @param  array<int, Setting>  $settings  Scoped, validated settings.
     * @param  array<int, Integration>  $integrations  Optional provider integrations.
     * @param  Closure|null  $enabled  Explicit boolean feature gate.
     * @param  array<int, string>  $dependencies  Required feature identifiers.
     * @param  array<int, Guide>  $guides  Namespaced contextual help.
     * @param  array<int, MailSender>  $mailers  Selectable portal mail senders.
     * @param  array<int, BackupStorage>  $backupStorage  Selectable backup location providers.
     * @param  array<int, ServiceType>  $serviceTypes  Purchasable services with their own plan catalogues.
     * @return void
     */
    public function __construct(
        public string $id,
        public string $title,
        public array $pages = [],
        public array $cards = [],
        public array $forms = [],
        public array $settings = [],
        public array $integrations = [],
        public ?Closure $enabled = null,
        public array $dependencies = [],
        public array $guides = [],
        public array $mailers = [],
        public array $backupStorage = [],
        public array $serviceTypes = [],
    ) {}
}
