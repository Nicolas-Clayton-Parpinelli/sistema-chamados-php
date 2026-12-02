<?php
/** @var App\Domain\Priority $priority */
?>
<span class="priority priority--<?= e($priority->value) ?>"><span class="priority__bars" aria-hidden="true"><i></i><i></i><i></i></span><?= e($priority->label()) ?></span>
