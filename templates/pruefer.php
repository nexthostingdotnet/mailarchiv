<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
/** @var array{ungueltig: bool} $_ */
/** @var \OCP\IL10N $l */
?>
<?php if ($_['ungueltig']): ?>
<div class="guest-box" style="margin: 80px auto; max-width: 480px; text-align: center;">
	<h2><?php p($l->t('This access link is not valid')); ?></h2>
	<p><?php p($l->t('It may have expired or been blocked. Please ask the company that gave you the link.')); ?></p>
</div>
<?php else: ?>
<div id="mailarchiv-pruefer"></div>
<?php endif; ?>
