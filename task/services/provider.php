<?php
defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use Merserwis\Plugin\Task\AiMarkdown\Extension\AiMarkdownTask;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $dispatcher = $container->get(DispatcherInterface::class);
                $config     = (array) PluginHelper::getPlugin('task', 'aimarkdown');

                // Joomla 5 takes the dispatcher first, Joomla 6 only the configuration (as in the system plugin)
                $firstParam = (new \ReflectionMethod(CMSPlugin::class, '__construct'))->getParameters()[0] ?? null;
                $legacyCtor = $firstParam && (string) $firstParam->getType() === DispatcherInterface::class;

                $plugin = $legacyCtor ? new AiMarkdownTask($dispatcher, $config) : new AiMarkdownTask($config);
                $plugin->setDispatcher($dispatcher);
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
