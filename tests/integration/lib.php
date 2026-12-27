<?php

// Shared bootstrap for the integration tests. They run inside a throw-away Mautic instance (see tests/env.sh):
// they delete contacts and empty the audit log.

declare(strict_types=1);

ob_start(); // Mautic 4 starts a PHP session for reports, which fails after output

use Mautic\LeadBundle\Entity\Lead;

// Mautic 4: the project root is the docroot
$root = getenv('MAUTIC_ROOT') ?: '/usr/src/mautic';
chdir($root);
define('MAUTIC_ROOT_DIR', $root);
require $root.'/autoload.php';

// Mautic's services are private; a kernel with its own cache makes all of them reachable for the test.
class DoiTestKernel extends AppKernel implements Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface
{
    public function process(Symfony\Component\DependencyInjection\ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (preg_match('/^(jw\.|mautic\.|form\.factory$)/', $id)) {
                $definition->setPublic(true);
            }
        }
        foreach ($container->getAliases() as $id => $alias) {
            if (preg_match('/^(jw\.|mautic\.|form\.factory$)/', $id) && $container->hasDefinition((string) $alias)) {
                $alias->setPublic(true);
            }
        }
    }

    public function getProjectDir(): string
    {
        return (new AppKernel('prod', false))->getProjectDir();
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir().'/doitest';
    }

    protected function getContainerClass(): string
    {
        return 'DoiTestContainer';
    }
}

$kernel = new DoiTestKernel('prod', false);
$kernel->boot();
$container = $kernel->getContainer();
$db        = $container->get('doctrine.orm.entity_manager')->getConnection();
$p         = MAUTIC_TABLE_PREFIX;
$failures  = 0;
$passes    = 0;

function check(string $what, bool $ok, $info = ''): void
{
    global $failures, $passes;
    $ok ? ++$passes : ++$failures;
    printf("%s  %s%s\n", $ok ? 'OK  ' : 'FAIL', $what, '' === $info || $ok ? '' : '  ['.json_encode($info).']');
}

function finish(): void
{
    global $failures, $passes;
    printf("%d passed, %d failed\n", $passes, $failures);
    exit($failures ? 1 : 0);
}

function service(string $id)
{
    global $container;

    return $container->get($id);
}

function one(string $sql, array $params = [])
{
    global $db;

    return $db->fetchOne($sql, $params);
}

function contact(string $email, array $fields = []): Lead
{
    $model = service('mautic.lead.model.lead');
    $lead  = new Lead();
    $model->setFieldValues($lead, ['email' => $email] + $fields, false, false);
    $model->saveEntity($lead);

    return $lead;
}

/** The configuration a DOI mail link carries. */
function doiConfig(Lead $lead, array $extra = []): array
{
    return $extra + [
        'lead_id'   => $lead->getId(),
        'leadEmail' => $lead->getEmail(),
        'url'       => 'http://doi.test/thanks',
        'hash'      => bin2hex(random_bytes(8)),
        'add_tags'  => ['doi-confirmed'],
    ];
}

function confirm(Lead $lead, array $extra = []): void
{
    service('jw.doi.actionhelper')->applyDoiActions(doiConfig($lead, $extra));
}

function console(string $command): string
{
    global $root;
    exec('php '.escapeshellarg($root.'/bin/console').' '.$command.' 2>&1', $out, $code);
    if ($code) {
        throw new RuntimeException($command.': '.implode("\n", $out));
    }

    return implode("\n", $out);
}
