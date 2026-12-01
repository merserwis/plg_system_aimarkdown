<?php
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/** Runs before and after all the extensions of the package. */
class pkg_aimarkdownInstallerScript
{
    /** The task plugin was there before this installation (then it keeps its state). */
    private bool $taskPluginExisted = true;

    /** The log table and its queries are MySQL / MariaDB only: refused before anything is installed. */
    public function preflight($type, $parent): bool
    {
        if ($type === 'uninstall') {
            return true;
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        if ($db->getServerType() !== 'mysql') {
            // shortcut: English only - the package has no language file, and such sites are rare
            Factory::getApplication()->enqueueMessage('AI Markdown for Gridbox needs a MySQL or MariaDB database (this site uses ' . $db->getServerType() . ').', 'error');

            return false;
        }
        $this->taskPluginExisted = (bool) $db->setQuery($db->getQuery(true)->select('COUNT(*)')
            ->from($db->quoteName('#__extensions'))->where($this->taskPlugin($db)))->loadResult();

        return true;
    }

    /** The task plugin (new in 1.8.0) only offers a routine to the Scheduler: switched on when it comes. */
    public function postflight($type, $parent): void
    {
        if ($type === 'uninstall' || $this->taskPluginExisted) {
            return;
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery($db->getQuery(true)->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')->where($this->taskPlugin($db)))->execute();
    }

    private function taskPlugin(DatabaseInterface $db): array
    {
        return [
            $db->quoteName('type') . ' = ' . $db->quote('plugin'),
            $db->quoteName('folder') . ' = ' . $db->quote('task'),
            $db->quoteName('element') . ' = ' . $db->quote('aimarkdown'),
        ];
    }
}
