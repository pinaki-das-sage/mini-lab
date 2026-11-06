<?php
/**
 * Purpose: Renders the shared closing markup and learning-project footer for IntelliFlow Hub pages.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

/**
 * Closes a standard IntelliFlow Hub HTML page.
 */
function intelliFlowRenderPageEnd(): void
{
    echo <<<HTML
    </main>
    <footer class="site-footer">
        <p>IntelliFlow Hub &middot; Graduate onboarding mini-project &middot; Local development only</p>
    </footer>
</body>
</html>
HTML;
}
