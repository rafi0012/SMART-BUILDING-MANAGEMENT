<?php
declare(strict_types=1);

/**
 * RentEase - Shared HTML Footer
 * Optional $pageScripts (string) for page-specific inline/external scripts.
 */
?>
<?php if (is_logged_in()): ?>
</main>
<footer class="bg-white border-top px-4 py-3 text-muted small d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span>&copy; <?= date('Y') ?> <?= e(APP_NAME) ?> &mdash; <?= e(APP_TAGLINE) ?></span>
    <span>Phase 1 Core Platform &middot; Multi-Building Ready Architecture</span>
</footer>
</div><!-- /.app-main -->
</div><!-- /.app-shell -->
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script src="<?= e(url('assets/js/app.js')) ?>"></script>
<?php if (!empty($pageScripts)): ?>
    <?= $pageScripts ?>
<?php endif; ?>
</body>
</html>
