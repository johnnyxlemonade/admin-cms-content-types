<?php

declare(strict_types=1);

use Lemonade\Admin\Editor\AdminEditor\Field\AdminEditorFieldDefinition;
use Lemonade\Admin\Editor\AdminEditor\Rendering\AdminEditorFieldRenderer;
use Lemonade\Admin\Editor\AdminEditor\Rendering\AdminEditorRenderContext;

/**
 * Renders the standard route-base controls with conditional static prefixes
 *
 * @var AdminEditorFieldRenderer $adminEditorFields
 * @var AdminEditorFieldDefinition $routeBaseRelationField
 * @var list<AdminEditorFieldDefinition> $routePrefixFields
 * @var AdminEditorRenderContext $renderContext
 * @var bool $relationRouteBase
 */
?>
<div data-lemonade-conditional>
    <div class="row g-3 admin-editor-field-group">
        <div class="col-12"><?= $adminEditorFields->render($routeBaseRelationField, $renderContext, 'cms.content-types') ?></div>
    </div>
    <div data-lemonade-conditional-panel=""<?= $relationRouteBase ? ' hidden' : '' ?>>
        <div class="row g-3 admin-editor-field-group">
            <?php foreach ($routePrefixFields as $routePrefixField): ?>
                <div class="col-12 col-md-4"><?= $adminEditorFields->render($routePrefixField, $renderContext, 'cms.content-types') ?></div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
