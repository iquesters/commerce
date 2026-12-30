<?php

namespace Iquesters\Commerce\Database\Seeders;

use Iquesters\Foundation\Support\Author;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Support\EarlyBird;
use Iquesters\Foundation\Database\Seeders\BaseSeeder;
use Iquesters\Foundation\Models\Module;
use Spatie\Permission\Models\Role;
use Iquesters\Foundation\Support\Uid;
use Iquesters\UserInterface\Support\TableComponents;

class CommerceSeeder extends BaseSeeder
{
    /** Sees Products and Discounts (data limited to the organisations they manage). */
    public const MANAGE_PERMISSION = 'manage-products';

    /** Super-admins and organisation admins ("admin"). */
    public const MODULE_ROLES = ['super-admin', 'admin'];

    public const PRODUCT_FORM = 'product-details';

    public const DISCOUNT_FORM = 'product-discount-details';

    public const ORDER_CANCEL_FORM = 'order-cancel';

    public const ORDER_TABLE = 'order-table';

    /** What the Orders list shows for an opened order: the order, then (while it can be) cancelling it. */
    private const ORDER_DETAILS = ['component' => 'order.details'];

    protected string $moduleName = 'commerce';

    protected string $description = 'commerce module: products, bundles, prices, discounts, coupon codes, orders';

    protected array $metas = [
        'module_icon' => 'fas fa-box',
        'module_sidebar_menu' => [
            [
                'key' => 'products',
                'icon' => 'fas fa-box',
                'label' => 'Products',
                'permission' => self::MANAGE_PERMISSION,
                'table_schema' => [
                    'slug' => 'product-table',
                    'name' => 'Products',
                    'description' => 'Products of the organisations you manage',
                    'schema' => [
                        'entity' => 'products',
                        'history' => true,
                        // Rows from the product module (limited to the organisations the user manages).
                        'data_url' => '/products/data',
                        'create' => ['form' => self::PRODUCT_FORM, 'label' => 'Add product'],
                        'row_component' => 'product.summary',
                        'dt-options' => [
                            'columns' => [
                                ['data' => 'name', 'title' => 'Name', 'visible' => true, 'link' => true, 'form-schema-uid' => self::PRODUCT_FORM],
                                ['data' => 'type', 'title' => 'Type', 'visible' => true],
                                ['data' => 'price_label', 'title' => 'Price', 'visible' => true],
                                ['data' => 'on_sale', 'title' => 'On sale', 'visible' => true, 'orderable' => false],
                                ['data' => 'stock_label', 'title' => 'Stock', 'visible' => true, 'orderable' => false],
                                ['data' => 'organisation', 'title' => 'Organisation', 'visible' => true],
                                ['data' => 'status', 'title' => 'Status', 'visible' => true],
                            ],
                            'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
                        ],
                        'default_view_mode' => 'inbox',
                    ],
                ],
            ],
            [
                'key' => 'discounts',
                'icon' => 'fas fa-tags',
                'label' => 'Discounts & coupons',
                'permission' => self::MANAGE_PERMISSION,
                'table_schema' => [
                    'slug' => 'product-discount-table',
                    'name' => 'Discounts',
                    'description' => 'Automatic discounts and coupon codes',
                    'schema' => [
                        'entity' => 'product_discounts',
                        'history' => true,
                        'data_url' => '/products/discounts/data',
                        'create' => ['form' => self::DISCOUNT_FORM, 'label' => 'Add discount'],
                        'dt-options' => [
                            'columns' => [
                                ['data' => 'name', 'title' => 'Name', 'visible' => true, 'link' => true, 'form-schema-uid' => self::DISCOUNT_FORM],
                                ['data' => 'how', 'title' => 'How', 'visible' => true],
                                ['data' => 'amount_label', 'title' => 'Discount', 'visible' => true],
                                ['data' => 'applies_to', 'title' => 'Applies to', 'visible' => true],
                                ['data' => 'used', 'title' => 'Used', 'visible' => true],
                                ['data' => 'status', 'title' => 'Status', 'visible' => true],
                            ],
                            'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
                        ],
                        'default_view_mode' => 'inbox',
                    ],
                ],
            ],
            [
                'key' => 'orders',
                'icon' => 'fas fa-receipt',
                'label' => 'Orders',
                'permission' => self::MANAGE_PERMISSION,
                'table_schema' => [
                    'slug' => self::ORDER_TABLE,
                    'name' => 'Orders',
                    'description' => 'What people bought from your organisation, and where each payment is',
                    'schema' => [
                        'entity' => 'orders',
                        'history' => true,
                        'data_url' => '/orders/data',
                        'row_component' => 'order.summary',
                        'record' => [
                            self::ORDER_DETAILS,
                            ['form' => self::ORDER_CANCEL_FORM, 'mode' => 'edit', 'title' => 'Cancel the order', 'when' => ['can_cancel' => '1']],
                        ],
                        'dt-options' => [
                            'columns' => [
                                ['data' => 'reference', 'title' => 'Reference', 'visible' => true, 'link' => true, 'form-schema-uid' => self::ORDER_CANCEL_FORM],
                                ['data' => 'buyer', 'title' => 'Buyer', 'visible' => true],
                                ['data' => 'total_label', 'title' => 'Total', 'visible' => true],
                                ['data' => 'status_label', 'title' => 'Status', 'visible' => true],
                                ['data' => 'organisation', 'title' => 'Organisation', 'visible' => true],
                                ['data' => 'created_at', 'title' => 'Created', 'visible' => true],
                            ],
                            'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
                        ],
                        'default_view_mode' => 'inbox',
                    ],
                ],
            ],
        ],
    ];

    /**
     * Its tables as entities (foundation's EntityDefinitions): whose record it is, which fields are
     * personal (masked in logs, in the person's export), what it belongs to. Changed only by this
     * module's own code: the generic entity API may only read them (platform admins).
     */
    protected array $entities = [
        'products' => ['table_name' => 'products', 'fields' => [], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
        'product_price_phases' => ['table_name' => 'product_price_phases', 'fields' => [], 'parent' => ['products', 'product_id'], 'api_writes' => false],
        'product_bundle_items' => ['table_name' => 'product_bundle_items', 'fields' => [], 'parent' => ['products', 'bundle_id'], 'api_writes' => false],
        'product_discounts' => ['table_name' => 'product_discounts', 'fields' => [], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
        'product_discount_redemptions' => ['table_name' => 'product_discount_redemptions', 'fields' => [], 'person' => 'user_id', 'parent' => ['product_discounts', 'product_discount_id'], 'api_writes' => false],
        'orders' => ['table_name' => 'orders', 'fields' => [], 'person' => 'user_id', 'personal' => ['buyer_name', 'buyer_email', 'buyer_phone', 'notes'], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
        'order_lines' => ['table_name' => 'order_lines', 'fields' => [], 'parent' => ['orders', 'order_id'], 'api_writes' => false],
        'order_reservations' => ['table_name' => 'order_reservations', 'fields' => [], 'parent' => ['orders', 'order_id'], 'api_writes' => false],
        'order_status_histories' => ['table_name' => 'order_status_histories', 'fields' => [], 'personal' => ['note'], 'parent' => ['orders', 'order_id'], 'api_writes' => false],
        'order_sequences' => ['table_name' => 'order_sequences', 'fields' => [], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
    ];

    protected array $permissions = [
        self::MANAGE_PERMISSION,
    ];

    protected function seedCustom(): void
    {
        $roles = collect(self::MODULE_ROLES)->mapWithKeys(fn (string $name) => [$name => Role::findOrCreate($name, 'web')]);
        $roles['admin']->givePermissionTo(self::MANAGE_PERMISSION);
        Module::where('name', $this->moduleName)->first()?->assignRoles($roles->pluck('id')->all());

        // The module's forms are rebuilt on every seed (the module owns them).
        $this->upsertForm(self::PRODUCT_FORM, 'Product', self::productForm());
        $this->upsertForm(self::DISCOUNT_FORM, 'Discount', self::discountForm());
        $this->upsertForm(self::ORDER_CANCEL_FORM, 'Cancel order', self::orderCancelForm());

        // A list made before its components gets them (what an admin set stays).
        TableComponents::give('product-table', 'product.summary');
        TableComponents::give(self::ORDER_TABLE, 'order.summary', [[['html' => '/orders/{uid}/summary', 'title' => 'Order'], self::ORDER_DETAILS]]);
    }

    public static function productForm(): array
    {
        $options = fn (array $values) => array_map(fn ($v) => ['value' => $v, 'label' => Str::headline($v)], $values);

        return [
            'defaultFieldSize' => 'auto',
            // Opened from the list: the whole product, not only its row.
            'dataEndpoint' => '/products/data/{uid}',
            'submitButtonLabel' => 'Save',
            'modes' => [
                'create' => ['endpoint' => '/products', 'method' => 'POST'],
                'edit' => ['endpoint' => '/products/{uid}', 'method' => 'PUT', 'allowDelete' => false],
                // Products are switched off (status), not deleted: sales may point at them.
                // Opened, a product shows as the component; Edit shows these fields.
                'view' => ['component' => 'product.details', 'allowDelete' => false],
            ],
            'fields' => [
                ['id' => 'product', 'type' => 'section', 'label' => 'Product', 'description' => 'What it is and who sells it.'],
                ['id' => 'organisation_id', 'label' => 'Organisation', 'type' => 'select', 'required' => true, 'optionsFrom' => ['url' => '/products/options/organisations']],
                ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. Silk saree, Membership 2027, Event pass'],
                ['id' => 'type', 'label' => 'Type', 'type' => 'select', 'required' => true, 'options' => $options(Product::TYPES), 'helperText' => 'Bundle: several products sold together at one price.'],
                ['id' => 'kind', 'label' => 'Is it a physical item?', 'type' => 'radio', 'required' => true, 'default' => Product::KIND_VIRTUAL, 'options' => [
                    ['value' => Product::KIND_VIRTUAL, 'label' => 'No: access or a service (membership, ticket, donation)'],
                    ['value' => Product::KIND_PHYSICAL, 'label' => 'Yes: something handed over or shipped (e.g. a saree, a T-shirt)'],
                ]],
                ['id' => 'visibility', 'label' => 'Who can buy it', 'type' => 'select', 'required' => true, 'default' => Product::VISIBILITY_PUBLIC, 'options' => [
                    ['value' => Product::VISIBILITY_PUBLIC, 'label' => 'Anyone, where it is offered'],
                    ['value' => Product::VISIBILITY_PRIVATE, 'label' => 'Only admins can give it (e.g. crew, invited guests)'],
                ]],
                ['id' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'default' => Product::STATUS_ACTIVE, 'options' => [
                    ['value' => Product::STATUS_ACTIVE, 'label' => 'Active: can be sold'],
                    ['value' => Product::STATUS_INACTIVE, 'label' => 'Inactive: not sold'],
                ]],
                ['id' => 'description', 'label' => 'Description', 'type' => 'textarea', 'rows' => 3, 'maxLength' => 5000],

                ['id' => 'pricing', 'type' => 'section', 'label' => 'Price', 'description' => 'Discounts and coupon codes are set under Discounts & coupons.'],
                ['id' => 'custom_amount', 'label' => 'The buyer chooses the amount (e.g. a donation)', 'type' => 'checkbox'],
                ['id' => 'price', 'showWhen' => ['field' => 'custom_amount', 'equals' => false], 'label' => 'Price', 'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01', 'helperText' => 'For a bundle: the price of everything in it together.'],
                ...EarlyBird::fields(),
                ['id' => 'min_amount', 'showWhen' => ['field' => 'custom_amount', 'equals' => true], 'label' => 'Minimum amount', 'type' => 'number', 'min' => 0, 'step' => '0.01', 'placeholder' => 'No minimum'],
                ['id' => 'offer_with_every_order', 'showWhen' => ['field' => 'type', 'equals' => 'donation'], 'label' => 'Offer with every paid order', 'type' => 'checkbox', 'helperText' => 'People paying for anything of this organisation (event tickets, a membership) see an optional donation before paying.'],
                ['id' => 'max_amount', 'showWhen' => ['field' => 'custom_amount', 'equals' => true], 'label' => 'Maximum amount', 'type' => 'number', 'min' => 0, 'step' => '0.01', 'placeholder' => 'No maximum'],
                // A donation's ask: amounts to pick with one tap, one highlighted, and why to give.
                ['id' => 'donation_amounts', 'showWhen' => ['field' => 'type', 'equals' => 'donation'], 'label' => 'Suggested amounts', 'type' => 'text', 'maxLength' => 200, 'placeholder' => 'e.g. 500, 1000, 2000, 5000', 'helperText' => 'Shown as buttons to pick with one tap (up to 6), plus "Other amount". Each must be within the minimum and maximum above. Empty: just an amount box.'],
                ['id' => 'donation_highlight', 'showWhen' => ['field' => 'type', 'equals' => 'donation'], 'label' => 'Highlight this amount', 'type' => 'number', 'min' => 0, 'step' => '0.01', 'placeholder' => 'e.g. 1000', 'helperText' => 'One of the suggested amounts, marked "Suggested". Empty: none.'],
                ['id' => 'donation_message', 'showWhen' => ['field' => 'type', 'equals' => 'donation'], 'label' => 'Why give', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 500, 'placeholder' => 'e.g. Your gift funds scholarships for students of our school.', 'helperText' => 'A line or two shown with the amounts: what the money does.'],
                ['id' => 'currency', 'label' => 'Currency', 'type' => 'text', 'maxLength' => 3, 'placeholder' => 'INR', 'helperText' => 'Three letters (e.g. INR, USD).'],

                ['id' => 'bundle', 'showWhen' => ['field' => 'type', 'equals' => 'bundle'], 'type' => 'section', 'label' => 'Products in the bundle', 'description' => "Each product with its price inside the bundle; together they make the bundle's price. A product's own price minus its price here shows as the discount (e.g. a membership ₹300 at ₹0)."],
                ['id' => 'bundle_items', 'showWhen' => ['field' => 'type', 'equals' => 'bundle'], 'label' => 'Products in the bundle', 'type' => 'repeater', 'addLabel' => 'Add product', 'fields' => [
                    ['id' => 'product_id', 'label' => 'Product', 'type' => 'select', 'required' => true, 'optionsFrom' => ['url' => '/products/options/items']],
                    ['id' => 'quantity', 'label' => 'Quantity', 'type' => 'number', 'min' => 1, 'placeholder' => '1'],
                    ['id' => 'price_in_bundle', 'label' => 'Price in the bundle', 'type' => 'number', 'required' => true, 'min' => 0],
                ]],

                ['id' => 'validity_section', 'showWhen' => ['field' => 'kind', 'equals' => Product::KIND_VIRTUAL], 'type' => 'section', 'label' => 'Validity', 'description' => 'How long what is bought lasts (e.g. a membership till 31 Dec 2027). Physical items have none.'],
                ['id' => 'validity', 'showWhen' => ['field' => 'kind', 'equals' => Product::KIND_VIRTUAL], 'label' => 'Valid', 'type' => 'select', 'default' => Product::VALIDITY_NONE, 'options' => [
                    ['value' => Product::VALIDITY_NONE, 'label' => 'Always (no end)'],
                    ['value' => Product::VALIDITY_FIXED, 'label' => 'Between two dates'],
                    ['value' => Product::VALIDITY_DURATION, 'label' => 'For a time from the purchase'],
                ]],
                ['id' => 'valid_from', 'showWhen' => ['field' => 'validity', 'equals' => Product::VALIDITY_FIXED], 'label' => 'Valid from', 'type' => 'date', 'required' => true],
                ['id' => 'valid_until', 'showWhen' => ['field' => 'validity', 'equals' => Product::VALIDITY_FIXED], 'label' => 'Valid until', 'type' => 'date', 'required' => true],
                ['id' => 'valid_for', 'showWhen' => ['field' => 'validity', 'equals' => Product::VALIDITY_DURATION], 'label' => 'Valid for', 'type' => 'number', 'min' => 1, 'required' => true],
                ['id' => 'valid_unit', 'showWhen' => ['field' => 'validity', 'equals' => Product::VALIDITY_DURATION], 'label' => 'Unit', 'type' => 'select', 'required' => true, 'options' => [
                    ['value' => 'days', 'label' => 'Days'], ['value' => 'months', 'label' => 'Months'], ['value' => 'years', 'label' => 'Years'],
                ]],

                ['id' => 'sale', 'type' => 'section', 'label' => 'When it is sold', 'description' => 'While active it is always on sale, unless you set dates.'],
                ['id' => 'limit_sale', 'label' => 'Sell only between dates', 'type' => 'checkbox'],
                ['id' => 'sale_from', 'showWhen' => ['field' => 'limit_sale', 'equals' => true], 'label' => 'On sale from', 'type' => 'datetime-local'],
                ['id' => 'sale_until', 'showWhen' => ['field' => 'limit_sale', 'equals' => true], 'label' => 'On sale until', 'type' => 'datetime-local'],

                ['id' => 'stock', 'type' => 'section', 'label' => 'Inventory', 'description' => 'Your code for it, and how many you have to sell (e.g. sarees in the shop, seats in a hall).'],
                ['id' => 'sku', 'label' => 'SKU (your product code)', 'type' => 'text', 'maxLength' => 100, 'placeholder' => 'e.g. SAREE-SILK-RED'],
                ['id' => 'track_stock', 'label' => 'Limit the number sold', 'type' => 'checkbox'],
                ['id' => 'stock_quantity', 'showWhen' => ['field' => 'track_stock', 'equals' => true], 'label' => 'How many can be sold', 'type' => 'number', 'min' => 0, 'required' => true],
            ],
        ];
    }

    public static function discountForm(): array
    {
        return [
            'defaultFieldSize' => 'auto',
            'submitButtonLabel' => 'Save',
            'modes' => [
                'create' => ['endpoint' => '/products/discounts', 'method' => 'POST'],
                'edit' => ['endpoint' => '/products/discounts/{uid}', 'method' => 'PUT', 'allowDelete' => false],
                // Switched off (status), not deleted: redemptions point at them.
                'view' => ['allowDelete' => false],
            ],
            'fields' => [
                ['id' => 'organisation_id', 'label' => 'Organisation', 'type' => 'select', 'required' => true, 'optionsFrom' => ['url' => '/products/options/organisations']],
                ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'helperText' => 'e.g. Early bird, Senior batch.'],
                ['id' => 'amount', 'type' => 'section', 'label' => 'Discount', 'description' => 'How much it takes off, and whether people enter a code.'],
                ['id' => 'kind', 'label' => 'Kind', 'type' => 'select', 'required' => true, 'options' => [
                    ['value' => 'percent', 'label' => 'Percent off'],
                    ['value' => 'fixed', 'label' => 'Fixed amount off'],
                ]],
                ['id' => 'value', 'label' => 'Value', 'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01'],
                ['id' => 'code', 'label' => 'Coupon code', 'type' => 'text', 'maxLength' => 40, 'helperText' => 'Empty: applied automatically. Otherwise people enter this code.'],
                ['id' => 'applies', 'type' => 'section', 'label' => 'Applies to', 'description' => 'One product, every product of a type, or all your products.'],
                ['id' => 'product_id', 'label' => 'Product', 'type' => 'select', 'optionsFrom' => ['url' => '/products/options/products']],
                ['id' => 'product_type', 'label' => 'Or every product of type', 'type' => 'select', 'options' => [
                    ['value' => '', 'label' => '—'],
                    ...array_map(fn ($v) => ['value' => $v, 'label' => Str::headline($v)], Product::TYPES),
                ]],
                ['id' => 'limits', 'type' => 'section', 'label' => 'Dates and limits', 'description' => 'Leave empty for no limit.'],
                ['id' => 'valid_from', 'label' => 'Valid from', 'type' => 'datetime-local'],
                ['id' => 'valid_until', 'label' => 'Valid until', 'type' => 'datetime-local'],
                ['id' => 'max_uses', 'label' => 'Uses in total', 'type' => 'number', 'min' => 1, 'helperText' => 'How many times it can be used altogether. Leave empty for unlimited.'],
                ['id' => 'max_uses_per_user', 'label' => 'Uses per person', 'type' => 'number', 'min' => 1, 'helperText' => 'How many times one person can use it. Leave empty for unlimited.'],
                ['id' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => [
                    ['value' => 'active', 'label' => 'Active'],
                    ['value' => 'inactive', 'label' => 'Inactive'],
                ]],
            ],
        ];
    }

    public static function orderCancelForm(): array
    {
        return [
            'endpoint' => '/orders/{uid}/cancel',
            'method' => 'POST',
            'submitButtonLabel' => 'Cancel the order',
            'allowCancel' => false,
            'defaultFieldSize' => 12,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                ['id' => 'reason', 'label' => 'Why', 'type' => 'textarea', 'rows' => 2, 'required' => true, 'maxLength' => 1000,
                    'helperText' => 'Cancelling gives its stock back. A paid order can\'t be cancelled here.'],
            ],
        ];
    }

    private function upsertForm(string $slug, string $name, array $schema): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }

        $existing = DB::table('form_schemas')->where('slug', $slug)->first(['uid', 'created_at']);
        DB::table('form_schemas')->updateOrInsert(['slug' => $slug], [
            ...Author::system(),
            'uid' => $existing->uid ?? Uid::make(),
            'name' => $name,
            'description' => "Product module form ({$slug}); commerce:seed rebuilds it",
            'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'active',
            'created_at' => $existing->created_at ?? now(),
            'updated_at' => now(),
        ]);
    }
}
