<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

use Magento\Framework\Module\Dir\Reader as ModuleDirReader;

/**
 * Reads templates from modules.
 *
 * Each *.json file in the directory "templates" of these modules is one template:
 *
 *   <type name="MageOS\Workflows\Model\Template\BundledTemplateSource">
 *       <arguments>
 *           <argument name="packDirectories" xsi:type="array">
 *               <item name="mageos" xsi:type="string">MageOS_WorkflowsTemplates</item>
 *               <item name="acme"   xsi:type="string">Acme_WorkflowTemplates</item>
 *           </argument>
 *       </arguments>
 *   </type>
 *
 * A file that can't be read is left out, so that the others still work.
 */
class BundledTemplateSource implements TemplateSourceInterface
{
    private const TEMPLATES_SUBDIR = '/templates';

    /**
     * @var array<string, string>|null code => absolute file path, memoized
     */
    private ?array $pathsByCode = null;

    /**
     * @var array<string, TemplateSummary>|null code => summary, memoized
     */
    private ?array $summaries = null;

    /**
     * @param string[] $packDirectories module names whose `templates/` dir is scanned
     */
    public function __construct(
        private readonly ModuleDirReader $moduleDirReader,
        private readonly array $packDirectories = []
    ) {
    }

    /**
     * @inheritDoc
     */
    public function list(): array
    {
        $this->scan();
        return array_values($this->summaries ?? []);
    }

    /**
     * @inheritDoc
     */
    public function get(string $code): string
    {
        $this->scan();
        $path = $this->pathsByCode[$code] ?? null;
        if ($path === null) {
            throw new TemplateNotFoundException(__('No workflow template with code "%1" is available.', $code));
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new TemplateNotFoundException(__('The workflow template "%1" could not be read.', $code));
        }
        return $contents;
    }

    /**
     * @inheritDoc
     */
    public function has(string $code): bool
    {
        $this->scan();
        return isset($this->pathsByCode[$code]);
    }

    /**
     * Of two templates with the same code, the first one counts
     */
    private function scan(): void
    {
        if ($this->summaries !== null) {
            return;
        }
        $this->summaries = [];
        $this->pathsByCode = [];

        foreach ($this->packDirectories as $module) {
            $directory = $this->resolveDirectory((string) $module);
            if ($directory === null) {
                continue;
            }
            $files = glob($directory . '/*.json') ?: [];
            sort($files);
            foreach ($files as $file) {
                $summary = $this->readSummary($file);
                if ($summary === null) {
                    continue;
                }
                $code = $summary->getCode();
                if ($code === '' || isset($this->pathsByCode[$code])) {
                    continue;
                }
                $this->pathsByCode[$code] = $file;
                $this->summaries[$code] = $summary;
            }
        }
    }

    private function resolveDirectory(string $module): ?string
    {
        if ($module === '') {
            return null;
        }
        try {
            // An empty type is the directory of the module itself
            $base = rtrim($this->moduleDirReader->getModuleDir('', $module), '/');
        } catch (\Throwable $e) {
            return null;
        }
        $directory = $base . self::TEMPLATES_SUBDIR;
        return is_dir($directory) ? $directory : null;
    }

    /**
     * Read the start with the template metadata to avoid opening every file a second time in the gallery.
     */
    private function readSummary(string $file): ?TemplateSummary
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            return null;
        }
        $decoded = json_decode($contents, true);
        if (!is_array($decoded)) {
            return null;
        }
        $node = $decoded['template'] ?? null;
        $workflow = $decoded['workflow'] ?? null;
        return is_array($node) ? TemplateSummary::fromTemplateNode($node, is_array($workflow) ? $workflow : []) : null;
    }
}
