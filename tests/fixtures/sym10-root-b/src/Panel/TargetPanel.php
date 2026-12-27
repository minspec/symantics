<?php

declare(strict_types=1);

namespace WorkspaceB\Panel;

use WorkspaceB\Vocabulary\AsPanel;

/**
 * Intentionally shifted line offset so Workspace B's declaration site for
 * demo.panel/checkout differs from Workspace A even though the relative path
 * src/Panel/TargetPanel.php is identical.
 */
#[AsPanel('checkout')]
final class BetaCheckoutPanel
{
}
