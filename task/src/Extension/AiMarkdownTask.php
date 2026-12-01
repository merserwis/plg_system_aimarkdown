<?php
/**
 * @package     AI Markdown for Gridbox
 * @copyright   Copyright (C) 2026 Merserwis. All rights reserved.
 * @license     AGPL-3.0-or-later
 */

namespace Merserwis\Plugin\Task\AiMarkdown\Extension;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Event\SubscriberInterface;

\defined('_JEXEC') or die;

/**
 * A routine of the Joomla Scheduler that makes /llms.txt again. Without it the file is made again only
 * when a visitor opens a page that is not served from a cache, after the interval of the settings.
 * The work is done by the system plugin AI Markdown for Gridbox, with its settings.
 */
final class AiMarkdownTask extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    protected const TASKS_MAP = [
        'aimarkdown.llmstxt' => [
            'langConstPrefix' => 'PLG_TASK_AIMARKDOWN_LLMSTXT',
            'method'          => 'regenerateLlmsTxt',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList' => 'advertiseRoutines',
            'onExecuteTask'     => 'standardRoutineHandler',
        ];
    }

    protected function regenerateLlmsTxt(ExecuteTaskEvent $event): int
    {
        if (!PluginHelper::isEnabled('system', 'aimarkdown')) {
            $this->logTask($this->getApplication()->getLanguage()->_('PLG_TASK_AIMARKDOWN_SYSTEM_DISABLED'), 'warning');

            return Status::KNOCKOUT;
        }

        $result = $this->getApplication()->bootPlugin('aimarkdown', 'system')->regenerateLlmsTxtByTask();
        $this->logTask((string) ($result['message'] ?? ''), empty($result['success']) ? 'warning' : 'info');

        return empty($result['success']) ? Status::KNOCKOUT : Status::OK;
    }
}
