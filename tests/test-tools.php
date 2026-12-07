<?php
/** @noinspection PhpUndefinedClassInspection */

if (class_exists('WP_UnitTestCase')) {
    final class WebMCP_Tools_Test extends WP_UnitTestCase {
        public function test_known_tool_input_is_accepted(): void {
            $error = '';
            $this->assertTrue(\WebMCP_Layer\Tools::validate_input('site_search', ['q' => 'webmcp'], $error), $error);
        }

        public function test_unknown_fields_are_rejected(): void {
            $error = '';
            $this->assertFalse(\WebMCP_Layer\Tools::validate_input('site_search', ['q' => 'webmcp', 'secret' => 'x'], $error));
        }

        public function test_mutation_input_is_bounded(): void {
            $error = '';
            $this->assertFalse(\WebMCP_Layer\Tools::validate_input('woo_cart_add', ['product_id' => 1, 'qty' => 101], $error));
        }

        public function test_checkout_input_rejects_raw_payment_data(): void {
            if (!class_exists('WooCommerce')) $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            $error = '';
            $this->assertFalse(\WebMCP_Layer\Tools::validate_input('woo_checkout_create', [
                'payment_method' => 'cod',
                'payment_data' => ['card_number' => '4111111111111111'],
            ], $error));
        }

        public function test_checkout_input_accepts_bounded_address(): void {
            if (!class_exists('WooCommerce')) $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            $error = '';
            $this->assertTrue(\WebMCP_Layer\Tools::validate_input('woo_checkout_create', [
                'payment_method' => 'cod',
                'idempotency_key' => 'bounded-address',
                'billing' => [
                    'first_name' => 'Test',
                    'last_name' => 'Customer',
                    'country' => 'US',
                    'email' => 'test@example.com',
                ],
            ], $error), $error);
        }

        public function test_checkout_create_schema_requires_idempotency_key(): void {
            if (!class_exists('WooCommerce')) $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            $create = \WebMCP_Layer\Tools::get('woo_checkout_create')['inputSchema'];
            $preview = \WebMCP_Layer\Tools::get('woo_checkout_preview')['inputSchema'];

            $this->assertContains('idempotency_key', $create['required']);
            $this->assertSame(1, $create['properties']['idempotency_key']['minLength']);
            $this->assertNotContains('idempotency_key', $preview['required']);
        }

        public function test_checkout_create_accepts_idempotency_key_from_header(): void {
            if (!class_exists('WooCommerce')) $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            wc_load_cart();
            WC()->cart->empty_cart();

            // The browser bridge moves idempotency_key out of the JSON body
            // and into this header, so schema validation must still pass.
            $request = new WP_REST_Request('POST', '/webmcp/v1/checkout/create');
            $request->set_header('Content-Type', 'application/json');
            $request->set_header('X-WebMCP-Idempotency-Key', 'pr6-header-only');
            $request->set_body(wp_json_encode(['payment_method' => 'cod']));

            $response = \WebMCP_Layer\WooCommerce::checkout_create($request);

            $this->assertSame('webmcp_checkout_empty_cart', $response->get_data()['code']);
        }

        public function test_password_protected_published_post_is_not_exposed(): void {
            $post_id = self::factory()->post->create([
                'post_status'   => 'publish',
                'post_password' => 'secret',
                'post_content'  => 'private content',
            ]);
            $request = new WP_REST_Request('GET', '/webmcp/v1/post');
            $request->set_param('id', $post_id);

            $response = \WebMCP_Layer\REST::get_post($request);

            $this->assertSame(404, $response->get_status());
        }

        public function test_native_input_size_limit_is_enforced(): void {
            $previous = get_option(\WebMCP_Layer\Admin::OPTION_KEY, []);
            update_option(\WebMCP_Layer\Admin::OPTION_KEY, array_merge((array) $previous, [
                'enabled'           => 1,
                'tool_site_search'    => 1,
                'request_size_limit' => 1024,
            ]));

            $result = \WebMCP_Layer\REST::authorize_native_tool('site_search', ['q' => str_repeat('x', 2048)]);

            update_option(\WebMCP_Layer\Admin::OPTION_KEY, $previous);
            $this->assertWPError($result);
            $this->assertSame('webmcp_request_too_large', $result->get_error_code());
        }

        public function test_idempotency_replays_for_a_stable_anonymous_cookie(): void {
            $key = 'test-' . wp_generate_uuid4();
            $request = new WP_REST_Request('POST', '/webmcp/v1/test');
            $request->set_header('Cookie', 'wp_test_session=stable');
            $request->set_header('X-WebMCP-Idempotency-Key', $key);
            $calls = 0;
            $callback = static function () use (&$calls) {
                $calls++;
                return new WP_REST_Response(['ok' => true], 200);
            };

            \WebMCP_Layer\REST::with_idempotency($request, 'test_tool', $callback);
            $replay = \WebMCP_Layer\REST::with_idempotency($request, 'test_tool', $callback);

            $this->assertSame(1, $calls);
            $this->assertSame('1', $replay->get_headers()['X-WebMCP-Idempotent-Replay']);
        }

        public function test_admin_sanitize_preserves_existing_options_and_adds_safe_defaults(): void {
            $previous = get_option(\WebMCP_Layer\Admin::OPTION_KEY, []);
            update_option(\WebMCP_Layer\Admin::OPTION_KEY, [
                'enabled'          => 1,
                'tool_site_search'   => 1,
                'rate_limit_enabled' => 1,
            ]);

            $sanitized = \WebMCP_Layer\Admin::sanitize(['enabled' => 1]);

            update_option(\WebMCP_Layer\Admin::OPTION_KEY, $previous);
            $this->assertSame(1, $sanitized['tool_site_search']);
            $this->assertSame('read', $sanitized['cap_woo_cart_remove']);
            $this->assertSame('publish_posts', $sanitized['cap_bp_activity_create']);
        }

        public function test_settings_form_save_turns_off_unticked_checkboxes(): void {
            $previous = get_option(\WebMCP_Layer\Admin::OPTION_KEY, []);
            \WebMCP_Layer\Admin::settings();
            update_option(\WebMCP_Layer\Admin::OPTION_KEY, \WebMCP_Layer\Admin::sanitize([
                'enabled'            => 1,
                'tool_site_search'   => 1,
                'rate_limit_enabled' => 1,
            ]));

            update_option(\WebMCP_Layer\Admin::OPTION_KEY, [
                '_form'              => '1',
                'rate_limit_enabled' => '1',
                'cap_site_search'    => '',
            ]);
            $saved = get_option(\WebMCP_Layer\Admin::OPTION_KEY);

            update_option(\WebMCP_Layer\Admin::OPTION_KEY, ['tool_site_get_post' => 0]);
            $partial = get_option(\WebMCP_Layer\Admin::OPTION_KEY);

            update_option(\WebMCP_Layer\Admin::OPTION_KEY, $previous);
            $this->assertSame(0, $saved['enabled']);
            $this->assertSame(0, $saved['tool_site_search']);
            $this->assertSame(1, $saved['rate_limit_enabled']);
            $this->assertArrayNotHasKey('_form', $saved);
            $this->assertSame(0, $partial['enabled']);
            $this->assertSame(0, $partial['tool_site_get_post']);
            $this->assertSame(1, $partial['rate_limit_enabled']);
        }

        public function test_activation_seeds_sanitized_defaults(): void {
            $previous = get_option(\WebMCP_Layer\Admin::OPTION_KEY, null);
            delete_option(\WebMCP_Layer\Admin::OPTION_KEY);

            try {
                \WebMCP_Layer\Plugin::activate();
                $options = get_option(\WebMCP_Layer\Admin::OPTION_KEY, []);

                $this->assertSame(1, $options['enabled']);
                $this->assertSame(3, $options['_schema_version']);
                $this->assertSame('publish_posts', $options['cap_bp_activity_create']);
            } finally {
                if ($previous === null) {
                    delete_option(\WebMCP_Layer\Admin::OPTION_KEY);
                } else {
                    update_option(\WebMCP_Layer\Admin::OPTION_KEY, $previous);
                }
            }
        }

        public function test_deactivation_preserves_settings_for_reactivation(): void {
            $previous = get_option(\WebMCP_Layer\Admin::OPTION_KEY, null);
            update_option(\WebMCP_Layer\Admin::OPTION_KEY, [
                'enabled' => 0,
                '_schema_version' => 2,
            ]);

            try {
                \WebMCP_Layer\Plugin::deactivate();
                $options = get_option(\WebMCP_Layer\Admin::OPTION_KEY, []);
                $this->assertSame(0, $options['enabled']);
            } finally {
                if ($previous === null) {
                    delete_option(\WebMCP_Layer\Admin::OPTION_KEY);
                } else {
                    update_option(\WebMCP_Layer\Admin::OPTION_KEY, $previous);
                }
            }
        }

        public function test_unknown_menu_location_returns_not_found(): void {
            $request = new WP_REST_Request('GET', '/webmcp/v1/menu');
            $request->set_param('location', 'webmcp_missing_location');

            $response = \WebMCP_Layer\Core::get_menu($request);

            $this->assertSame(404, $response->get_status());
        }

        public function test_unassigned_known_menu_location_does_not_fall_back(): void {
            $menu_id = wp_create_nav_menu('WebMCP fallback test menu');
            $this->assertIsInt($menu_id);
            $previous_locations = get_theme_mod('nav_menu_locations', null);
            set_theme_mod('nav_menu_locations', ['primary' => 0, 'footer' => $menu_id]);

            try {
                $request = new WP_REST_Request('GET', '/webmcp/v1/menu');
                $request->set_param('location', 'primary');
                $response = \WebMCP_Layer\Core::get_menu($request);
            } finally {
                if ($previous_locations === null) {
                    remove_theme_mod('nav_menu_locations');
                } else {
                    set_theme_mod('nav_menu_locations', $previous_locations);
                }
                wp_delete_nav_menu($menu_id);
            }

            $this->assertSame(404, $response->get_status());
        }

        public function test_unassigned_menu_requires_theme_options_capability(): void {
            $menu_id = wp_create_nav_menu('WebMCP private test menu');
            $this->assertIsInt($menu_id);
            $previous_user = get_current_user_id();
            wp_set_current_user(0);

            try {
                $request = new WP_REST_Request('GET', '/webmcp/v1/menu');
                $request->set_param('menu_id', $menu_id);

                $response = \WebMCP_Layer\Core::get_menu($request);

                $this->assertSame(403, $response->get_status());
            } finally {
                wp_set_current_user($previous_user);
                wp_delete_nav_menu($menu_id);
            }
        }

        public function test_assigned_menu_query_is_bounded(): void {
            $menu_id = wp_create_nav_menu('WebMCP public test menu');
            $this->assertIsInt($menu_id);
            wp_update_nav_menu_item($menu_id, 0, [
                'menu-item-title'  => 'Home',
                'menu-item-url'    => home_url('/'),
                'menu-item-status' => 'publish',
            ]);

            $previous_locations = get_theme_mod('nav_menu_locations', null);
            set_theme_mod('nav_menu_locations', ['primary' => $menu_id]);
            $posts_per_page = null;
            $capture = static function ($query) use (&$posts_per_page) {
                if ($query->get('post_type') === 'nav_menu_item') {
                    $posts_per_page = $query->get('posts_per_page');
                }
            };
            add_action('pre_get_posts', $capture);

            try {
                $request = new WP_REST_Request('GET', '/webmcp/v1/menu');
                $request->set_param('location', 'primary');
                $response = \WebMCP_Layer\Core::get_menu($request);
            } finally {
                remove_action('pre_get_posts', $capture);
                if ($previous_locations === null) {
                    remove_theme_mod('nav_menu_locations');
                } else {
                    set_theme_mod('nav_menu_locations', $previous_locations);
                }
                wp_delete_nav_menu($menu_id);
            }

            $this->assertSame(200, $response->get_status());
            $this->assertSame(100, (int) $posts_per_page);
        }

        public function test_site_search_disables_found_rows(): void {
            $previous = null;
            $capture = static function ($query) use (&$previous) {
                if ($query->get('post_type') === 'post' && $query->get('s') === 'webmcp-query-test') {
                    $previous = $query->get('no_found_rows');
                }
            };
            add_action('pre_get_posts', $capture);

            $post_id = self::factory()->post->create([
                'post_status' => 'publish',
                'post_title'  => 'webmcp-query-test',
            ]);
            $request = new WP_REST_Request('GET', '/webmcp/v1/search');
            $request->set_param('q', 'webmcp-query-test');
            $request->set_param('type', 'post');
            \WebMCP_Layer\REST::search($request);

            remove_action('pre_get_posts', $capture);
            wp_delete_post($post_id, true);

            $this->assertTrue($previous);
        }

        public function test_site_search_without_type_returns_posts_and_pages(): void {
            $post_id = self::factory()->post->create([
                'post_status' => 'publish',
                'post_title'  => 'webmcp-default-type-test post',
            ]);
            $page_id = self::factory()->post->create([
                'post_type'   => 'page',
                'post_status' => 'publish',
                'post_title'  => 'webmcp-default-type-test page',
            ]);

            $request = new WP_REST_Request('GET', '/webmcp/v1/search');
            $request->set_param('q', 'webmcp-default-type-test');
            $ids = array_map('absint', array_column(\WebMCP_Layer\REST::search($request)->get_data()['results'], 'id'));

            $this->assertContains($post_id, $ids);
            $this->assertContains($page_id, $ids);

            $request->set_param('type', 'page');
            $ids = array_map('absint', array_column(\WebMCP_Layer\REST::search($request)->get_data()['results'], 'id'));

            $this->assertSame([$page_id], $ids);
        }

        public function test_generic_product_search_uses_visible_woocommerce_products(): void {
            if (!class_exists('WooCommerce') || !function_exists('wc_get_products') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $visible = new WC_Product_Simple();
            $visible->set_name('WebMCP visible product');
            $visible->set_status('publish');
            $visible->set_catalog_visibility('visible');
            $visible->save();

            $hidden = new WC_Product_Simple();
            $hidden->set_name('WebMCP hidden product');
            $hidden->set_status('publish');
            $hidden->set_catalog_visibility('hidden');
            $hidden->save();

            try {
                $request = new WP_REST_Request('GET', '/webmcp/v1/search');
                $request->set_param('q', 'WebMCP');
                $request->set_param('type', 'product');
                $results = \WebMCP_Layer\REST::search($request)->get_data()['results'];
                $ids = array_map('absint', array_column($results, 'id'));

                $this->assertContains($visible->get_id(), $ids);
                $this->assertNotContains($hidden->get_id(), $ids);
            } finally {
                wp_delete_post($visible->get_id(), true);
                wp_delete_post($hidden->get_id(), true);
            }
        }

        public function test_product_get_hides_descriptions_of_password_protected_products(): void {
            if (!class_exists('WooCommerce') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $protected = new WC_Product_Simple();
            $protected->set_name('WebMCP protected product');
            $protected->set_status('publish');
            $protected->set_post_password('secret');
            $protected->set_description('SECRET-DESCRIPTION');
            $protected->set_short_description('SECRET-SHORT');
            $protected->save();

            $open = new WC_Product_Simple();
            $open->set_name('WebMCP open product');
            $open->set_status('publish');
            $open->set_description('PUBLIC-DESCRIPTION');
            $open->set_short_description('PUBLIC-SHORT');
            $open->save();

            wp_set_current_user(0);
            try {
                $request = new WP_REST_Request('GET', '/webmcp/v1/products/get');
                $request->set_param('product_id', $protected->get_id());
                $response = \WebMCP_Layer\WooCommerce::product_get($request);
                $data = $response->get_data();

                $this->assertSame(200, $response->get_status());
                $this->assertSame('', $data['description']);
                $this->assertSame('', $data['short_description']);
                $this->assertStringNotContainsString('SECRET-', wp_json_encode($data));

                $request->set_param('product_id', $open->get_id());
                $data = \WebMCP_Layer\WooCommerce::product_get($request)->get_data();

                $this->assertSame('PUBLIC-DESCRIPTION', $data['description']);
                $this->assertSame('PUBLIC-SHORT', $data['short_description']);
            } finally {
                wp_delete_post($protected->get_id(), true);
                wp_delete_post($open->get_id(), true);
            }
        }

        public function test_cart_add_rejects_quantity_outside_supported_range(): void {
            if (!class_exists('WooCommerce') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $product = new WC_Product_Simple();
            $product->set_name('WebMCP quantity bounds product');
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_regular_price('10');
            $product->save();

            try {
                wc_load_cart();
                WC()->cart->empty_cart();

                $request = new WP_REST_Request('POST', '/webmcp/v1/cart/add');
                $request->set_param('product_id', $product->get_id());
                $request->set_param('qty', 101);

                $response = \WebMCP_Layer\REST::cart_add($request);

                $this->assertSame(400, $response->get_status());
                $this->assertSame('webmcp_invalid_quantity', $response->get_data()['code']);
            } finally {
                if (function_exists('wc_clear_notices')) {
                    wc_clear_notices();
                }
                WC()->cart->empty_cart();
                wp_delete_post($product->get_id(), true);
            }
        }

        public function test_cart_view_returns_raw_numeric_total(): void {
            if (!class_exists('WooCommerce') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $product = new WC_Product_Simple();
            $product->set_name('WebMCP cart total product');
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_regular_price('10');
            $product->save();

            try {
                wc_load_cart();
                WC()->cart->empty_cart();
                WC()->cart->add_to_cart($product->get_id(), 2);
                WC()->cart->calculate_totals();

                $response = \WebMCP_Layer\REST::cart_view(new WP_REST_Request('GET', '/webmcp/v1/cart'));
                $total = $response->get_data()['totals']['total'];

                $this->assertStringNotContainsString('<', $total);
                $this->assertTrue(is_numeric($total), 'totals.total should be numeric, got: ' . $total);
                $this->assertEquals(20, (float) $total);
            } finally {
                if (function_exists('wc_clear_notices')) {
                    wc_clear_notices();
                }
                WC()->cart->empty_cart();
                wp_delete_post($product->get_id(), true);
            }
        }

        public function test_cart_add_honors_woocommerce_validation_filters(): void {
            if (!class_exists('WooCommerce') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $product = new WC_Product_Simple();
            $product->set_name('WebMCP validation product');
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_regular_price('10');
            $product->save();

            $reject = static function () {
                return false;
            };
            add_filter('woocommerce_add_to_cart_validation', $reject, 10, 5);

            try {
                wc_load_cart();
                WC()->cart->empty_cart();

                $request = new WP_REST_Request('POST', '/webmcp/v1/cart/add');
                $request->set_param('product_id', $product->get_id());
                $request->set_param('qty', 1);

                $response = \WebMCP_Layer\REST::cart_add($request);

                $this->assertSame(400, $response->get_status());
                $this->assertSame('webmcp_cart_add_rejected', $response->get_data()['code']);
                $this->assertSame([], WC()->cart->get_cart());
            } finally {
                remove_filter('woocommerce_add_to_cart_validation', $reject, 10);
                if (function_exists('wc_clear_notices')) {
                    wc_clear_notices();
                }
                WC()->cart->empty_cart();
                wp_delete_post($product->get_id(), true);
            }
        }

        public function test_cart_add_increments_existing_quantity_after_cart_rehydration(): void {
            if (!class_exists('WooCommerce') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $product = new WC_Product_Simple();
            $product->set_name('WebMCP cart increment product');
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_regular_price('10');
            $product->save();

            global $wp_actions;
            $previous_cart_loads = $wp_actions['woocommerce_load_cart_from_session'] ?? 0;

            try {
                wc_load_cart();
                WC()->cart->empty_cart();

                $first = new WP_REST_Request('POST', '/webmcp/v1/cart/add');
                $first->set_param('product_id', $product->get_id());
                $first->set_param('qty', 1);
                $this->assertSame(200, \WebMCP_Layer\REST::cart_add($first)->get_status());

                WC()->cart->calculate_totals();
                $session_cart = [];
                foreach (WC()->cart->get_cart() as $key => $values) {
                    unset($values['data']);
                    $session_cart[$key] = $values;
                }
                WC()->session->set('cart', $session_cart);
                $wp_actions['woocommerce_load_cart_from_session'] = 0;
                WC()->cart = new WC_Cart();

                $second = new WP_REST_Request('POST', '/webmcp/v1/cart/add');
                $second->set_param('product_id', $product->get_id());
                $second->set_param('qty', 2);
                $response = \WebMCP_Layer\REST::cart_add($second);

                $this->assertSame(200, $response->get_status());
                $this->assertSame(2, $response->get_data()['added_qty']);
                $this->assertSame(3, (int) $response->get_data()['cart']['items'][0]['qty']);
            } finally {
                $wp_actions['woocommerce_load_cart_from_session'] = $previous_cart_loads;
                if (function_exists('wc_clear_notices')) {
                    wc_clear_notices();
                }
                WC()->cart->empty_cart();
                wp_delete_post($product->get_id(), true);
            }
        }

        public function test_cart_add_rejects_sold_individually_duplicate_after_cart_rehydration(): void {
            if (!class_exists('WooCommerce') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $product = new WC_Product_Simple();
            $product->set_name('WebMCP sold individually product');
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_regular_price('10');
            $product->set_sold_individually(true);
            $product->save();

            global $wp_actions;
            $previous_cart_loads = $wp_actions['woocommerce_load_cart_from_session'] ?? 0;

            try {
                wc_load_cart();
                WC()->cart->empty_cart();

                $first = new WP_REST_Request('POST', '/webmcp/v1/cart/add');
                $first->set_param('product_id', $product->get_id());
                $this->assertSame(200, \WebMCP_Layer\REST::cart_add($first)->get_status());

                WC()->cart->calculate_totals();
                $session_cart = [];
                foreach (WC()->cart->get_cart() as $key => $values) {
                    unset($values['data']);
                    $session_cart[$key] = $values;
                }
                WC()->session->set('cart', $session_cart);
                $wp_actions['woocommerce_load_cart_from_session'] = 0;
                WC()->cart = new WC_Cart();

                $second = new WP_REST_Request('POST', '/webmcp/v1/cart/add');
                $second->set_param('product_id', $product->get_id());
                $response = \WebMCP_Layer\REST::cart_add($second);

                $this->assertSame(400, $response->get_status());
                $this->assertSame('webmcp_cart_add_failed', $response->get_data()['code']);
            } finally {
                $wp_actions['woocommerce_load_cart_from_session'] = $previous_cart_loads;
                if (function_exists('wc_clear_notices')) {
                    wc_clear_notices();
                }
                WC()->cart->empty_cart();
                wp_delete_post($product->get_id(), true);
            }
        }

        public function test_checkout_create_copies_billing_address_to_shipping(): void {
            if (!class_exists('WooCommerce') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $response = $this->checkout_create_with_us_shipping_zone('US', 'CA', '94103');

            $this->assertSame(201, $response->get_status(), wp_json_encode($response->get_data()));
            $order = wc_get_order($response->get_data()['order_id']);
            $this->assertSame('1 Test Street', $order->get_shipping_address_1());
            $this->assertSame('US', $order->get_shipping_country());
            $this->assertCount(1, $order->get_shipping_methods());
        }

        public function test_checkout_create_refuses_address_without_shipping_method(): void {
            if (!class_exists('WooCommerce') || !class_exists('WC_Product_Simple')) {
                $this->markTestSkipped('WooCommerce is not active in the integration test environment.');
            }

            $before = count(wc_get_orders(['limit' => -1, 'return' => 'ids']));
            $response = $this->checkout_create_with_us_shipping_zone('GB', 'London', 'SW1A 1AA');

            $this->assertSame(400, $response->get_status(), wp_json_encode($response->get_data()));
            $this->assertSame('webmcp_checkout_rejected', $response->get_data()['code']);
            $this->assertCount($before, wc_get_orders(['limit' => -1, 'return' => 'ids']));
        }

        /**
         * Create a guest order for one shippable product in a store whose only
         * shipping zone covers the United States.
         */
        private function checkout_create_with_us_shipping_zone(string $country, string $state, string $postcode): WP_REST_Response {
            $product = new WC_Product_Simple();
            $product->set_name('WebMCP shippable product');
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_regular_price('20');
            $product->save();

            $zone = new WC_Shipping_Zone();
            $zone->set_zone_name('WebMCP United States');
            $zone->add_location('US', 'country');
            $zone->save();
            $instance_id = $zone->add_shipping_method('flat_rate');
            update_option('woocommerce_flat_rate_' . $instance_id . '_settings', ['enabled' => 'yes', 'title' => 'Flat rate', 'cost' => '15', 'tax_status' => 'none']);
            WC_Cache_Helper::get_transient_version('shipping', true);

            $previous_cheque = get_option('woocommerce_cheque_settings');
            update_option('woocommerce_cheque_settings', ['enabled' => 'yes']);
            WC()->payment_gateways()->init();

            try {
                wc_load_cart();
                WC()->cart->empty_cart();
                WC()->session->set('chosen_shipping_methods', ['flat_rate:' . $instance_id]);
                WC()->cart->add_to_cart($product->get_id(), 1);

                $request = new WP_REST_Request('POST', '/webmcp/v1/checkout/create');
                $request->set_param('payment_method', 'cheque');
                $request->set_param('idempotency_key', 'webmcp-test-' . $country);
                $request->set_param('billing', [
                    'first_name' => 'Test', 'last_name' => 'Buyer', 'address_1' => '1 Test Street', 'city' => 'Testville',
                    'state' => $state, 'postcode' => $postcode, 'country' => $country, 'email' => 'buyer@example.org', 'phone' => '5555555555',
                ]);

                return \WebMCP_Layer\WooCommerce::checkout_create($request);
            } finally {
                if (function_exists('wc_clear_notices')) {
                    wc_clear_notices();
                }
                WC()->cart->empty_cart();
                WC()->session->set('order_awaiting_payment', null);
                update_option('woocommerce_cheque_settings', $previous_cheque);
                WC()->payment_gateways()->init();
                $zone->delete();
                wp_delete_post($product->get_id(), true);
            }
        }

        public function test_discovery_headers_are_omitted_when_disabled(): void {
            $previous = get_option(\WebMCP_Layer\Admin::OPTION_KEY, []);
            update_option(\WebMCP_Layer\Admin::OPTION_KEY, array_merge((array) $previous, ['enabled' => 0]));

            try {
                $headers = ['X-Test' => 'keep'];
                $filtered = \WebMCP_Layer\Discovery::headers($headers);
            } finally {
                update_option(\WebMCP_Layer\Admin::OPTION_KEY, $previous);
            }

            $this->assertSame($headers, $filtered);
        }
    }
}
