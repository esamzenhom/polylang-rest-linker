<?php
/**
 * Plugin Name: Polylang REST API Translation Linker
 * Description: Exposes and manages Polylang post translation links via the WordPress REST API.
 * Version:     1.0.0
 * Author:      Your Name
 * Requires:    Polylang plugin active
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * -------------------------------------------------------------------------
 * 1. Add translation data to all REST API post responses
 *    GET /wp-json/wp/v2/posts/<id>  →  includes "translations" object
 * -------------------------------------------------------------------------
 */
add_action( 'rest_api_init', function () {

    // Target post types that Polylang manages (extend the array as needed)
    $post_types = get_post_types( [ 'show_in_rest' => true ], 'names' );

    foreach ( $post_types as $post_type ) {

        // --- READ: expose translations on every response ---
        register_rest_field(
            $post_type,
            'translations',
            [
                'get_callback'    => 'pll_rest_get_translations',
                'update_callback' => null,
                'schema'          => [
                    'description' => 'Polylang translation links keyed by language slug.',
                    'type'        => 'object',
                    'context'     => [ 'view', 'edit' ],
                ],
            ]
        );

        // --- READ: expose current post language ---
        register_rest_field(
            $post_type,
            'language',
            [
                'get_callback'    => 'pll_rest_get_language',
                'update_callback' => null,
                'schema'          => [
                    'description' => 'Polylang language slug for this post.',
                    'type'        => 'string',
                    'context'     => [ 'view', 'edit' ],
                ],
            ]
        );
    }

    // --- WRITE: link translations via a dedicated endpoint ---
    // POST /wp-json/polylang/v1/link-translations
    register_rest_route(
        'polylang/v1',
        '/link-translations',
        [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'pll_rest_link_translations',
            'permission_callback' => 'pll_rest_permission_check',
            'args'                => [
                'translations' => [
                    'required'          => true,
                    'type'              => 'object',
                    'description'       => 'Object of { lang_slug: post_id } pairs, e.g. {"en":1,"fr":2,"ar":3}',
                    'validate_callback' => 'pll_rest_validate_translations_arg',
                ],
            ],
        ]
    );

    // --- READ: get all translations for a post ---
    // GET /wp-json/polylang/v1/translations/<post_id>
    register_rest_route(
        'polylang/v1',
        '/translations/(?P<id>[\d]+)',
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'pll_rest_get_post_translations',
            'permission_callback' => '__return_true',
            'args'                => [
                'id' => [
                    'required'          => true,
                    'type'              => 'integer',
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]
    );

    // --- DELETE: unlink a translation ---
    // DELETE /wp-json/polylang/v1/link-translations/<post_id>
    register_rest_route(
        'polylang/v1',
        '/link-translations/(?P<id>[\d]+)',
        [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => 'pll_rest_unlink_translation',
            'permission_callback' => 'pll_rest_permission_check',
            'args'                => [
                'id' => [
                    'required'          => true,
                    'type'              => 'integer',
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]
    );
} );


/**
 * -------------------------------------------------------------------------
 * 2. Callback: return translations map for a post
 * -------------------------------------------------------------------------
 *
 * @param array           $post    REST prepared post array.
 * @param string          $field   Field name.
 * @param WP_REST_Request $request Current REST request.
 * @return array  e.g. [ 'en' => [ 'id' => 1, 'slug' => 'hello', 'link' => '...' ], ... ]
 */
function pll_rest_get_translations( $post, $field, $request ) {
    if ( ! function_exists( 'pll_get_post_translations' ) ) {
        return [];
    }

    $raw          = pll_get_post_translations( $post['id'] ); // [ lang => post_id ]
    $translations = [];

    foreach ( $raw as $lang => $post_id ) {
        $translations[ $lang ] = [
            'id'   => (int) $post_id,
            'slug' => get_post_field( 'post_name', $post_id ),
            'link' => get_permalink( $post_id ),
        ];
    }

    return $translations;
}


/**
 * -------------------------------------------------------------------------
 * 3. Callback: return the language slug for a post
 * -------------------------------------------------------------------------
 */
function pll_rest_get_language( $post, $field, $request ) {
    if ( ! function_exists( 'pll_get_post_language' ) ) {
        return '';
    }
    return pll_get_post_language( $post['id'] );
}


/**
 * -------------------------------------------------------------------------
 * 4. Callback: link translations (POST /polylang/v1/link-translations)
 * -------------------------------------------------------------------------
 *
 * Body (JSON):
 * {
 *   "translations": { "en": 10, "fr": 20, "ar": 30 }
 * }
 */
function pll_rest_link_translations( WP_REST_Request $request ) {
    if ( ! function_exists( 'pll_save_post_translations' ) ) {
        return new WP_Error(
            'polylang_missing',
            __( 'Polylang is not active.' ),
            [ 'status' => 500 ]
        );
    }

    $translations = $request->get_param( 'translations' ); // [ lang => post_id ]

    // Sanitize: ensure integer post IDs
    $sanitized = [];
    foreach ( $translations as $lang => $post_id ) {
        $lang     = sanitize_key( $lang );
        $post_id  = absint( $post_id );

        if ( ! get_post( $post_id ) ) {
            return new WP_Error(
                'invalid_post',
                sprintf( __( 'Post ID %d does not exist.' ), $post_id ),
                [ 'status' => 400 ]
            );
        }

        $sanitized[ $lang ] = $post_id;
    }

    pll_save_post_translations( $sanitized );

    return rest_ensure_response( [
        'success'      => true,
        'linked'       => $sanitized,
        'message'      => __( 'Translations linked successfully.' ),
    ] );
}


/**
 * -------------------------------------------------------------------------
 * 5. Callback: get all translations for a specific post ID
 *    GET /polylang/v1/translations/<id>
 * -------------------------------------------------------------------------
 */
function pll_rest_get_post_translations( WP_REST_Request $request ) {
    if ( ! function_exists( 'pll_get_post_translations' ) ) {
        return new WP_Error(
            'polylang_missing',
            __( 'Polylang is not active.' ),
            [ 'status' => 500 ]
        );
    }

    $post_id = $request->get_param( 'id' );

    if ( ! get_post( $post_id ) ) {
        return new WP_Error(
            'invalid_post',
            __( 'Post not found.' ),
            [ 'status' => 404 ]
        );
    }

    $raw          = pll_get_post_translations( $post_id );
    $translations = [];

    foreach ( $raw as $lang => $tid ) {
        $translations[ $lang ] = [
            'id'       => (int) $tid,
            'slug'     => get_post_field( 'post_name', $tid ),
            'title'    => get_the_title( $tid ),
            'link'     => get_permalink( $tid ),
            'language' => pll_get_post_language( $tid ),
        ];
    }

    return rest_ensure_response( [
        'post_id'      => $post_id,
        'translations' => $translations,
    ] );
}


/**
 * -------------------------------------------------------------------------
 * 6. Callback: unlink (remove) a post from its translation group
 *    DELETE /polylang/v1/link-translations/<id>
 * -------------------------------------------------------------------------
 */
function pll_rest_unlink_translation( WP_REST_Request $request ) {
    if ( ! function_exists( 'pll_get_post_translations' ) ) {
        return new WP_Error(
            'polylang_missing',
            __( 'Polylang is not active.' ),
            [ 'status' => 500 ]
        );
    }

    $post_id = $request->get_param( 'id' );

    if ( ! get_post( $post_id ) ) {
        return new WP_Error(
            'invalid_post',
            __( 'Post not found.' ),
            [ 'status' => 404 ]
        );
    }

    // Get existing translations, remove this post, re-save the group
    $translations = pll_get_post_translations( $post_id );
    $lang         = pll_get_post_language( $post_id );

    if ( isset( $translations[ $lang ] ) ) {
        unset( $translations[ $lang ] );
        pll_save_post_translations( $translations );
    }

    return rest_ensure_response( [
        'success'            => true,
        'unlinked_post_id'   => $post_id,
        'remaining_group'    => $translations,
        'message'            => __( 'Post removed from translation group.' ),
    ] );
}


/**
 * -------------------------------------------------------------------------
 * 7. Permission check – require edit_posts capability
 * -------------------------------------------------------------------------
 */
function pll_rest_permission_check() {
    if ( ! current_user_can( 'edit_posts' ) ) {
        return new WP_Error(
            'rest_forbidden',
            __( 'You do not have permission to manage translations.' ),
            [ 'status' => 403 ]
        );
    }
    return true;
}


/**
 * -------------------------------------------------------------------------
 * 8. Validate the "translations" argument
 * -------------------------------------------------------------------------
 */
function pll_rest_validate_translations_arg( $value ) {
    if ( ! is_array( $value ) || empty( $value ) ) {
        return new WP_Error(
            'invalid_param',
            __( '"translations" must be a non-empty object of { lang_slug: post_id }.' )
        );
    }
    return true;
}