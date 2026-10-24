<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Meta;

use SilverShop\CatalogData\Availability;
use SilverShop\CatalogData\CatalogProductData;
use SilverShop\Model\Buyable;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverShop\ProductFeed\Format\AbstractChannelFeed;
use SilverShop\ProductFeed\Format\FeedFormat;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;

/**
 * The Meta (Facebook & Instagram) Commerce channel (key {@code meta}): maps the shared {@link CatalogProductData}
 * onto Meta's catalog attributes, paired with {@link RssGFormat} (RSS 2.0). Registered into the product-feed core's
 * channel registry via config — the core stays Meta-agnostic.
 *
 * Meta's RSS-XML catalog feed deliberately reuses Google Merchant's {@code g:} field vocabulary (the RSS root
 * declares {@code xmlns:g="http://base.google.com/ns/1.0"}), so this map is almost identical to the Google
 * connector's. The Meta-specific deltas are deliberate and tested:
 *
 *  - {@code g:availability} uses Meta's **space-form** tokens ({@code "in stock"} / {@code "out of stock"} /
 *    {@code "preorder"} / {@code "available for order"}), not Google's underscore tokens — see
 *    {@see self::availabilityToken()};
 *  - {@code g:identifier_exists} is **not emitted** — it is a Google-only attribute Meta does not document;
 *  - {@code g:fb_product_category} (Meta's own taxonomy) is added, resolved from the product category tree via this
 *    module's {@link \SilverShop\ProductFeed\Meta\Extension\MetaProductCategoryExtension};
 *  - {@code g:google_product_category} is **reused** (guarded) when the Google connector is also installed, since
 *    Meta accepts and uses it.
 *
 * {@code g:id} is {@see CatalogProductData::feedId()} verbatim, so the Meta catalog product id equals the Google
 * feed id and the Meta Pixel / CAPI {@code content_ids} by construction (the whole point of the shared catalog-data
 * layer).
 */
class MetaChannelFeed extends AbstractChannelFeed
{
    use Configurable;

    /**
     * Whether to also emit {@code g:google_product_category}, reusing the Google connector's taxonomy mapping when
     * that connector is installed. Meta accepts the Google category (and uses it for tax), so emitting both is best;
     * harmlessly omitted when the Google connector is absent. On by default.
     */
    private static bool $emit_google_product_category = true;

    /**
     * How many leading segments to drop from {@code g:product_type} (the shop's own category path). 1 (default)
     * drops the catalogue root, e.g. "Shop > Books > E-Books" → "Books > E-Books". 0 keeps the whole path.
     */
    private static int $product_type_trim_segments = 1;

    /**
     * Attribute labels (case-insensitive) mapped to {@code g:color} / {@code g:size}.
     *
     * @var array<int, string>
     */
    private static array $color_attributes = ['color', 'colour'];

    /**
     * @var array<int, string>
     */
    private static array $size_attributes = ['size'];

    /**
     * Whether to emit {@code g:shipping} (Meta handles shipping account-side, so off by default).
     */
    private static bool $shipping_enabled = false;

    /**
     * Flat shipping rates emitted when {@see $shipping_enabled}: a list of {@code {country, service, price}}.
     *
     * @var array<int, array{country?: string, service?: string, price?: string}>
     */
    private static array $shipping = [];

    public function getChannelKey(): string
    {
        return 'meta';
    }

    public function getTitle(): string
    {
        return 'Meta (Facebook & Instagram)';
    }

    public function getFormat(): FeedFormat
    {
        return Injector::inst()->get(RssGFormat::class);
    }

    public function mapItem(CatalogProductData $data, ?Buyable $buyable = null): array
    {
        $attributes = $data->attributes();

        return [
            'g:id' => $data->feedId(),
            'title' => $data->title(),
            'description' => $data->description(),
            'link' => $data->link(),
            'g:image_link' => $data->imageLink(),
            'g:additional_image_link' => $data->additionalImageLinks(),
            'g:availability' => $this->availabilityToken($data->availability()),
            'g:price' => $data->formattedPrice(),
            'g:sale_price' => $data->formattedSalePrice(),
            'g:brand' => $data->brand(),
            'g:gtin' => $data->gtin(),
            'g:mpn' => $data->mpn(),
            'g:condition' => $data->condition()->value,
            'g:google_product_category' => $this->googleProductCategory($buyable),
            'g:fb_product_category' => $this->fbProductCategory($buyable),
            'g:product_type' => $this->trimmedProductType($data->productType()),
            'g:item_group_id' => $data->itemGroupId(),
            'g:color' => $this->attributeValue($attributes, (array) static::config()->get('color_attributes')),
            'g:size' => $this->attributeValue($attributes, (array) static::config()->get('size_attributes')),
            'g:shipping' => $this->shipping(),
            // NO 'g:identifier_exists' — a Google-only attribute Meta does not document (see class docblock).
        ];
    }

    /**
     * Meta's documented availability tokens — the **space** form, not Google's underscores. Meta has no
     * {@code backorder} token, so {@see Availability::Backorder} maps to its nearest documented value,
     * {@code "available for order"}.
     */
    private function availabilityToken(Availability $availability): string
    {
        return match ($availability) {
            Availability::InStock => 'in stock',
            Availability::OutOfStock => 'out of stock',
            Availability::Preorder => 'preorder',
            Availability::Backorder => 'available for order',
        };
    }

    /**
     * Resolve {@code g:google_product_category} by reusing the Google connector's taxonomy mapping, when that
     * connector is installed. Null when disabled, when the Google connector is absent, or when there is no mapping.
     * The Google extension method is called defensively (it is a soft, cross-connector dependency).
     */
    private function googleProductCategory(?Buyable $buyable): ?string
    {
        if (!static::config()->get('emit_google_product_category')) {
            return null;
        }

        $category = $this->primaryCategory($this->productFor($buyable));
        if (!$category instanceof ProductCategory || !$category->hasMethod('getActiveGoogleShoppingCategory')) {
            return null;
        }

        $googleCategory = $this->callMethod($category, 'getActiveGoogleShoppingCategory');
        if (!$googleCategory instanceof DataObject || !$googleCategory->exists()) {
            return null;
        }

        $googleId = trim((string) $googleCategory->getField('GoogleID'));

        return ($googleId !== '' && $googleId !== '0') ? $googleId : null;
    }

    /**
     * Resolve {@code g:fb_product_category} (Meta's own taxonomy) from the source buyable's category: its own value
     * or the nearest mapped ancestor, via this module's {@link MetaProductCategoryExtension}. Null when there is no
     * buyable, category or mapping.
     */
    private function fbProductCategory(?Buyable $buyable): ?string
    {
        $category = $this->primaryCategory($this->productFor($buyable));
        if (!$category instanceof ProductCategory || !$category->hasMethod('getActiveFbProductCategory')) {
            return null;
        }

        $value = trim((string) $category->getActiveFbProductCategory());

        return $value !== '' ? $value : null;
    }

    /**
     * The backing product for a buyable (a variation resolves to its parent), or null.
     */
    private function productFor(?Buyable $buyable): ?Product
    {
        $product = $buyable instanceof Variation ? $buyable->Product() : $buyable;

        return ($product instanceof Product && $product->exists()) ? $product : null;
    }

    private function primaryCategory(?Product $product): ?ProductCategory
    {
        if (!$product instanceof Product) {
            return null;
        }

        $parent = $product->Parent();
        if ($parent instanceof ProductCategory && $parent->exists()) {
            return $parent;
        }

        // Guarded: getCategories() does byIDs($ids), and in SS6 byIDs([]) throws "filter against an empty set".
        if ($product->getCategoryIDs() !== []) {
            $first = $product->getCategories()->first();
            if ($first instanceof ProductCategory) {
                return $first;
            }
        }

        return null;
    }

    private function trimmedProductType(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $segments = array_values(array_filter(
            array_map('trim', explode(' > ', $path)),
            static fn (string $s): bool => $s !== ''
        ));

        $trim = (int) static::config()->get('product_type_trim_segments');
        if ($trim > 0) {
            $segments = array_slice($segments, $trim);
        }

        return $segments === [] ? null : implode(' > ', $segments);
    }

    /**
     * First attribute value whose label (case-insensitive) is in $labels, or null.
     *
     * @param array<string, string> $attributes
     * @param array<int, string> $labels
     */
    private function attributeValue(array $attributes, array $labels): ?string
    {
        $wanted = array_map('strtolower', $labels);
        foreach ($attributes as $label => $value) {
            if (in_array(strtolower((string) $label), $wanted, true) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * {@code g:shipping} groups (a list of {@code {g:country, g:service, g:price}}) when shipping emission is on,
     * else [] (omitted).
     *
     * @return array<int, array<string, string>>
     */
    private function shipping(): array
    {
        if (!static::config()->get('shipping_enabled')) {
            return [];
        }

        $groups = [];
        foreach ((array) static::config()->get('shipping') as $rate) {
            if (!is_array($rate)) {
                continue;
            }
            $group = [];
            if (!empty($rate['country'])) {
                $group['g:country'] = (string) $rate['country'];
            }
            if (!empty($rate['service'])) {
                $group['g:service'] = (string) $rate['service'];
            }
            if (isset($rate['price']) && (string) $rate['price'] !== '') {
                $group['g:price'] = (string) $rate['price'];
            }
            if ($group !== []) {
                $groups[] = $group;
            }
        }

        return $groups;
    }

    /**
     * Call $method on $object when it exists (including extension-provided methods), else return $default. The
     * defensive caller for the Google connector's soft-dependency method, not known to static analysis here.
     *
     * @param array<int, mixed> $args
     */
    private function callMethod(?object $object, string $method, mixed $default = null, array $args = []): mixed
    {
        if ($object !== null && $object->hasMethod($method)) {
            return call_user_func_array([$object, $method], $args);
        }

        return $default;
    }
}
