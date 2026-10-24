<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Meta\Extension;

use SilverShop\Page\ProductCategory;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormField;
use SilverStripe\Forms\HeaderField;

/**
 * Adds a free-text Meta product-category value to a {@link ProductCategory} and resolves it up the category tree. A
 * product's {@code g:fb_product_category} comes from its category's value, or — when that category has none — the
 * nearest mapped ancestor, so setting a top-level category covers all its descendants.
 *
 * v1 is deliberately a plain string field (the editor pastes Meta's own taxonomy id or full path from Commerce
 * Manager): Meta's {@code fb_product_category} uses Meta's own taxonomy (distinct from Google's), and
 * {@code google_product_category} is usually sufficient, so bundling the full Meta taxonomy as a tree-pickable model
 * is a later (v2) refinement.
 *
 * @property string $FBProductCategory
 * @extends Extension<ProductCategory>
 */
class MetaProductCategoryExtension extends Extension
{
    private static array $db = [
        'FBProductCategory' => 'Varchar(255)',
    ];

    protected function updateCMSFields(FieldList $fields): void
    {
        // The field is auto-scaffolded (SilverShop Product scaffolds extension $db); enrich it in place rather than
        // re-creating it (which would duplicate the field), and group it under a Meta header.
        $field = $fields->dataFieldByName('FBProductCategory');
        if (!$field instanceof FormField) {
            return;
        }

        $field
            ->setTitle(_t(self::class . '.FBCategory', 'Meta product category'))
            ->setDescription(_t(
                self::class . '.FBCategoryDesc',
                'Used for the Meta (Facebook / Instagram) catalog feed. Paste the category id or full path from '
                . "Meta's product taxonomy. Sub-categories inherit this unless they set their own."
            ));

        $fields->insertBefore(
            'FBProductCategory',
            HeaderField::create('MetaFeedHeader', _t(self::class . '.MetaFeedHeader', 'Meta catalog'))
        );
    }

    /**
     * The Meta category effective for this product category: its own value if set, otherwise the nearest mapped
     * ancestor (walking up the ProductCategory tree). Null when nothing in the chain is mapped.
     */
    public function getActiveFbProductCategory(): ?string
    {
        $category = $this->owner;
        $guard = 0;

        while ($category instanceof ProductCategory && $category->exists() && $guard++ < 100) {
            $value = trim((string) $category->getField('FBProductCategory'));
            if ($value !== '') {
                return $value;
            }
            $category = $category->Parent();
        }

        return null;
    }
}
