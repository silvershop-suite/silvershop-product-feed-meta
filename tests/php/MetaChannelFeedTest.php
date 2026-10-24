<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Meta\Tests;

use SilverShop\CatalogData\Availability;
use SilverShop\CatalogData\CatalogProductData;
use SilverShop\CatalogData\CatalogProductDataFactory;
use SilverShop\CatalogData\Condition;
use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\AttributeValue;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverShop\ProductFeed\Meta\MetaChannelFeed;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * The Meta field map from a real {@link \SilverShop\CatalogData\CatalogProductData}: id/title/price, the Meta-specific
 * space-form availability tokens, condition, gtin/mpn, item_group_id for variants, color/size, product_type
 * root-trim, fb_product_category via the parent-walk, the dropped identifier_exists, and the id == content_ids tie.
 */
class MetaChannelFeedTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    private MetaChannelFeed $channel;
    private CatalogProductDataFactory $factory;
    private ProductCategory $shop;
    private ProductCategory $apparel;

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(ProductCategory::class, 'must_have_price', false);
        Config::modify()->set(Product::class, 'global_allow_purchase', true);
        Config::modify()->set(ShopConfigExtension::class, 'base_currency', 'EUR');

        $this->channel = MetaChannelFeed::create();
        $this->factory = CatalogProductDataFactory::create();

        $this->shop = ProductCategory::create(['Title' => 'Shop']);
        $this->shop->write();
        $this->apparel = ProductCategory::create(['Title' => 'Apparel', 'ParentID' => $this->shop->ID]);
        $this->apparel->write();
    }

    private function newProduct(array $data = []): Product
    {
        $product = Product::create(array_merge([
            'Title' => 'Rain Jacket',
            'BasePrice' => 89.95,
            'InternalItemID' => 'RJ-001',
            'AllowPurchase' => true,
            'ParentID' => $this->apparel->ID,
        ], $data));
        $product->write();

        return $product;
    }

    private function map(Product|Variation $buyable): array
    {
        return $this->channel->mapItem($this->factory->forBuyable($buyable), $buyable);
    }

    public function testChannelIdentity(): void
    {
        $this->assertSame('meta', $this->channel->getChannelKey());
        $this->assertSame('meta.xml', $this->channel->getFileName());
        $this->assertSame('Meta (Facebook & Instagram)', $this->channel->getTitle());
    }

    public function testCoreFieldMap(): void
    {
        $mapped = $this->map($this->newProduct());

        $this->assertSame('RJ-001', $mapped['g:id']);
        $this->assertSame('Rain Jacket', $mapped['title']);
        $this->assertSame('89.95 EUR', $mapped['g:price']);
        $this->assertSame('in stock', $mapped['g:availability']);
        $this->assertSame('new', $mapped['g:condition']);
        $this->assertStringStartsWith('http', $mapped['link']);
    }

    public function testAvailabilityTokensUseSpaceForm(): void
    {
        // The headline Meta delta vs Google: space-form tokens, not underscores.
        $inStock = $this->map($this->newProduct());
        $this->assertSame('in stock', $inStock['g:availability']);

        $outOfStock = $this->map($this->newProduct(['AllowPurchase' => false]));
        $this->assertSame('out of stock', $outOfStock['g:availability']);
    }

    public function testCraftedAvailabilityTokens(): void
    {
        // Exercise the full token map (incl. preorder / backorder → "available for order") off a crafted VO.
        $this->assertSame('preorder', $this->channel->mapItem($this->voWith(Availability::Preorder), null)['g:availability']);
        $this->assertSame(
            'available for order',
            $this->channel->mapItem($this->voWith(Availability::Backorder), null)['g:availability']
        );
    }

    public function testIdentifierExistsIsNeverEmitted(): void
    {
        // identifier_exists is a Google-only attribute; the Meta map must not carry it, even for a product with no
        // gtin / mpn / brand (which on Google would emit identifier_exists: no).
        $mapped = $this->map($this->newProduct());
        $this->assertArrayNotHasKey('g:identifier_exists', $mapped);
    }

    public function testMapsVoFieldsIncludingSalePrice(): void
    {
        // A crafted VO exercises the whole map (incl. sale price) independent of the pricing/discount stack.
        $vo = new CatalogProductData(
            'ID1',
            'GRP1',
            'Rain Jacket',
            'Waterproof.',
            'https://shop.example/p',
            'https://shop.example/i.jpg',
            ['https://shop.example/a.jpg', 'https://shop.example/b.jpg'],
            Availability::InStock,
            100.0,
            75.0,
            'EUR',
            'Acme',
            '4006381333931',
            'MPN1',
            null,
            Condition::New_,
            'Shop > Apparel',
            ['Colour' => 'Red', 'Size' => 'L'],
        );

        $mapped = $this->channel->mapItem($vo, null);

        $this->assertSame('ID1', $mapped['g:id']);
        $this->assertSame('GRP1', $mapped['g:item_group_id']);
        $this->assertSame('100.00 EUR', $mapped['g:price']);
        $this->assertSame('75.00 EUR', $mapped['g:sale_price']);
        $this->assertSame('Acme', $mapped['g:brand']);
        $this->assertSame('4006381333931', $mapped['g:gtin']);
        $this->assertSame('MPN1', $mapped['g:mpn']);
        $this->assertSame('Red', $mapped['g:color']);
        $this->assertSame('L', $mapped['g:size']);
        $this->assertSame('Apparel', $mapped['g:product_type']);
        $this->assertSame(['https://shop.example/a.jpg', 'https://shop.example/b.jpg'], $mapped['g:additional_image_link']);
        $this->assertArrayNotHasKey('g:identifier_exists', $mapped);
    }

    public function testItemGroupIdForVariation(): void
    {
        $product = $this->newProduct(['InternalItemID' => 'RJ-001']);
        $variation = Variation::create(['ProductID' => $product->ID, 'Price' => 89.95, 'InternalItemID' => 'RJ-001-RED']);
        $variation->write();

        $mapped = $this->map($variation);
        $this->assertSame('RJ-001-RED', $mapped['g:id']);
        $this->assertSame('RJ-001', $mapped['g:item_group_id']);
    }

    public function testSimpleProductHasNoItemGroupId(): void
    {
        $mapped = $this->map($this->newProduct());
        $this->assertNull($mapped['g:item_group_id']);
    }

    public function testColorAndSizeFromAttributes(): void
    {
        $product = $this->newProduct();
        $colourType = AttributeType::create(['Name' => 'Colour', 'Label' => 'Colour']);
        $colourType->write();
        $colour = AttributeValue::create(['Value' => 'Red', 'TypeID' => $colourType->ID]);
        $colour->write();
        $sizeType = AttributeType::create(['Name' => 'Size', 'Label' => 'Size']);
        $sizeType->write();
        $size = AttributeValue::create(['Value' => 'L', 'TypeID' => $sizeType->ID]);
        $size->write();

        $variation = Variation::create(['ProductID' => $product->ID, 'Price' => 89.95]);
        $variation->write();
        $variation->AttributeValues()->add($colour);
        $variation->AttributeValues()->add($size);

        $mapped = $this->map($variation);
        $this->assertSame('Red', $mapped['g:color']);
        $this->assertSame('L', $mapped['g:size']);
    }

    public function testProductTypeRootIsTrimmed(): void
    {
        // Default product_type_trim_segments = 1 drops the "Shop" root.
        $mapped = $this->map($this->newProduct());
        $this->assertSame('Apparel', $mapped['g:product_type']);
    }

    public function testProductTypeRootTrimConfigurable(): void
    {
        Config::modify()->set(MetaChannelFeed::class, 'product_type_trim_segments', 0);
        $mapped = $this->map($this->newProduct());
        $this->assertSame('Shop > Apparel', $mapped['g:product_type']);
    }

    public function testGtinAbsentWithoutProductIdentity(): void
    {
        // Without silvershop-suite/product-identity installed the factory resolves no gtin/mpn, so the map omits them
        // (null) — and crucially still emits no identifier_exists.
        $mapped = $this->map($this->newProduct());
        $this->assertNull($mapped['g:gtin']);
        $this->assertNull($mapped['g:mpn']);
        $this->assertArrayNotHasKey('g:identifier_exists', $mapped);
    }

    public function testFbProductCategoryFromCategoryMapping(): void
    {
        $this->apparel->FBProductCategory = 'apparel_123';
        $this->apparel->write();

        $mapped = $this->map($this->newProduct());
        $this->assertSame('apparel_123', $mapped['g:fb_product_category']);
    }

    public function testFbProductCategoryViaParentWalk(): void
    {
        // Mapped only on the top "Shop" category; the product sits under "Apparel" (no own value) → resolves via walk.
        $this->shop->FBProductCategory = 'root_1';
        $this->shop->write();

        $mapped = $this->map($this->newProduct());
        $this->assertSame('root_1', $mapped['g:fb_product_category']);
    }

    public function testFbProductCategoryOmittedWhenUnmapped(): void
    {
        $mapped = $this->map($this->newProduct());
        $this->assertNull($mapped['g:fb_product_category']);
    }

    public function testGoogleProductCategoryOmittedWhenGoogleConnectorAbsent(): void
    {
        // This connector does not depend on product-feed-google; with it absent the reuse is guarded and omitted.
        $mapped = $this->map($this->newProduct());
        $this->assertNull($mapped['g:google_product_category']);
    }

    public function testShippingOmittedByDefault(): void
    {
        $mapped = $this->map($this->newProduct());
        $this->assertSame([], $mapped['g:shipping']);
    }

    public function testShippingEmittedWhenEnabled(): void
    {
        Config::modify()->set(MetaChannelFeed::class, 'shipping_enabled', true);
        Config::modify()->set(MetaChannelFeed::class, 'shipping', [
            ['country' => 'NL', 'service' => 'Standard', 'price' => '4.95 EUR'],
        ]);

        $mapped = $this->map($this->newProduct());
        $this->assertSame([['g:country' => 'NL', 'g:service' => 'Standard', 'g:price' => '4.95 EUR']], $mapped['g:shipping']);
    }

    public function testIdEqualsFeedIdForProductAndVariation(): void
    {
        // The documented contract that ties the Meta catalog g:id to conversion-tracking-meta's content_ids:
        // g:id == CatalogProductDataFactory::feedId() for both a product and a variation.
        $product = $this->newProduct(['InternalItemID' => 'RJ-001']);
        $this->assertSame($this->factory->feedId($product), $this->map($product)['g:id']);

        $variation = Variation::create(['ProductID' => $product->ID, 'Price' => 89.95, 'InternalItemID' => 'RJ-001-RED']);
        $variation->write();
        $this->assertSame($this->factory->feedId($variation), $this->map($variation)['g:id']);
    }

    private function voWith(Availability $availability): CatalogProductData
    {
        return new CatalogProductData(
            'ID1',
            null,
            'Rain Jacket',
            'Waterproof.',
            'https://shop.example/p',
            null,
            [],
            $availability,
            100.0,
            null,
            'EUR',
            null,
            null,
            null,
            null,
            Condition::New_,
            null,
            [],
        );
    }
}
