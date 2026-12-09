<?php

declare(strict_types=1);

namespace Drupal\pagedesigner_mcp\Plugin\mcp_server\Tool;

use Drupal\pagedesigner_mcp\Service\PagedesignerMcpOperations;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Drupal\mcp_server\Plugin\ToolPluginBase;
use Mcp\Server\ClientGateway;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * MCP tool: get_content_inventory — thin adapter over PagedesignerMcpOperations.
 */
#[Tool(
  id: 'get_content_inventory',
  label: new TranslatableMarkup('Get content inventory'),
  description: new TranslatableMarkup('Count what the site holds without loading it: per node bundle the entities, the published ones, its Pagedesigner fields and how many published entities have a Pagedesigner root; on a Domain Source site also the domains (id, host, default, active) with their published entities per bundle. Call it before `get_migration_manifest` on a site of unknown size, then scope the manifest with `bundles` / `domain`.'),
  inputSchema: ['type' => 'object', 'properties' => new \stdClass(), 'required' => []],
  readOnly: TRUE,
  destructive: FALSE,
  idempotent: TRUE,
  openWorld: FALSE,
)]
final class GetContentInventory extends ToolPluginBase {

  protected PagedesignerMcpOperations $operations;

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    $instance = new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('current_user'),
    );
    $instance->operations = $container->get('pagedesigner_mcp.operations');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * Enabled by default: the module exists solely to expose these tools.
   */
  protected function defaultConfiguration(): array {
    return ['enabled' => TRUE];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): mixed {
    return $this->operations->execute('get_content_inventory', $arguments);
  }

}
