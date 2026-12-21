<?php
/**
 * Integration tests for link rewriting. No dependencies beyond WP-CLI.
 *
 * Run on a THROWAWAY site only: posts are created and deleted, and the upgrade
 * test deletes pending redirect rows.
 *
 *     wp eval-file wp-content/plugins/link-sentinel/tests/run.php throwaway
 *
 * HTTP is mocked, so nothing leaves the machine.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'throwaway' !== ( $args[0] ?? '' ) ) {
    echo "Refusing to run: pass the argument 'throwaway' on a disposable site.\n";
    return;
}

class Link_Sentinel_Test_Die extends Exception {}

class Link_Sentinel_Tests {
    public $routes = [];
    public $on_request = null;
    private $failures = [];
    private $posts = [];
    private $table;

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'link_sentinel_link_monitor';
        add_filter( 'pre_http_request', [ $this, 'mock' ], 10, 3 );
    }

    public function mock( $pre, $request, $url ) {
        if ( empty( $request['_link_sentinel_scan_request'] ) ) {
            return $pre;
        }
        if ( $this->on_request ) {
            ( $this->on_request )();
        }
        $key   = 0 === strpos( $url, home_url() ) ? substr( $url, strlen( home_url() ) ) : $url;
        $route = $this->routes[ $key ] ?? [ 200 ];
        return [
            'headers'  => isset( $route[1] ) ? [ 'location' => $route[1] ] : [],
            'body'     => '',
            'response' => [ 'code' => $route[0], 'message' => '' ],
            'cookies'  => [],
            'filename' => null,
        ];
    }

    private function same( $expected, $actual, $what ) {
        if ( $expected !== $actual ) {
            throw new RuntimeException( "$what\n      expected: " . var_export( $expected, true ) . "\n      actual:   " . var_export( $actual, true ) );
        }
    }

    private function post( $content, $extra = [] ) {
        $id = wp_insert_post( wp_slash( $extra + [ 'post_title' => 'LS test', 'post_status' => 'publish', 'post_content' => $content ] ), true );
        $this->posts[] = $id;
        return $id;
    }

    private function link( $href ) {
        return '<a href="' . $href . '">x</a>';
    }

    /** Raw database content, so a stale object cache cannot hide a problem. */
    private function content( $id ) {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) );
    }

    private function rows( $id ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE post_id = %d", $id ), ARRAY_A );
    }

    private function scan( $id, $auto = true ) {
        Link_Sentinel_Scanner::process_single_post( $id, [ 'auto_resolve' => $auto ] );
    }

    private function ajax( $method, $nonce_action, $data = [] ) {
        wp_set_current_user( 1 );
        $_POST    = $data + [ 'nonce' => wp_create_nonce( $nonce_action ) ];
        $_REQUEST = $_POST;
        $die      = static function () {
            return static function () {
                throw new Link_Sentinel_Test_Die();
            };
        };
        add_filter( 'wp_doing_ajax', '__return_true' );
        add_filter( 'wp_die_ajax_handler', $die );
        ob_start();
        try {
            Link_Sentinel_Ajax::$method();
        } catch ( Link_Sentinel_Test_Die $e ) {
            unset( $e );
        }
        $json = json_decode( ob_get_clean(), true );
        remove_filter( 'wp_doing_ajax', '__return_true' );
        remove_filter( 'wp_die_ajax_handler', $die );
        wp_set_current_user( 0 );
        kses_remove_filters(); // Switched on by the line above; it would alter later test posts.
        return $json;
    }

    private function assert_left_alone( $href ) {
        $id = $this->post( $this->link( $href ) );
        $this->scan( $id );
        $this->same( $this->link( $href ), $this->content( $id ), 'content changed' );
        $this->same( [], $this->rows( $id ), 'a working link was reported' );
    }

    private function assert_queued( $href, $final ) {
        $id = $this->post( $this->link( $href ) );
        $this->scan( $id );
        $this->same( $this->link( $href ), $this->content( $id ), 'content changed' );
        $rows = $this->rows( $id );
        $this->same( 1, count( $rows ), 'row count' );
        $this->same( 'pending', $rows[0]['resolution_status'], 'row status' );
        $this->same( $final, $rows[0]['final_url'], 'row destination' );
    }

    /* ---------- Existing behavior that must not change ---------- */

    public function test_pin_permanent_redirect_is_fixed_and_logged() {
        $this->routes = [ '/old1' => [ 301, home_url( '/new/' ) ] ];
        $id = $this->post( $this->link( '/old1#part' ) );
        $this->scan( $id );
        $this->same( $this->link( '/new/#part' ), $this->content( $id ), 'content' );
        $this->same( 'resolved', $this->rows( $id )[0]['resolution_status'], 'row status' );
    }

    public function test_pin_absolute_link_stays_absolute() {
        $this->routes = [ '/old2' => [ 308, home_url( '/new/' ) ] ];
        $id = $this->post( $this->link( home_url( '/old2' ) ) );
        $this->scan( $id );
        $this->same( $this->link( home_url( '/new/' ) ), $this->content( $id ), 'content' );
    }

    public function test_pin_temporary_redirect_is_queued() {
        $this->routes = [ '/old3' => [ 302, home_url( '/new/' ) ] ];
        $this->assert_queued( '/old3', '/new/' );
    }

    public function test_pin_404_is_reported() {
        $this->routes = [ '/gone' => [ 404 ] ];
        $id = $this->post( $this->link( '/gone' ) );
        $this->scan( $id );
        $this->same( $this->link( '/gone' ), $this->content( $id ), 'content' );
        $this->same( '404', (string) $this->rows( $id )[0]['http_status'], 'status' );
    }

    public function test_pin_auto_resolve_off_queues_permanent_redirect() {
        $this->routes = [ '/old5' => [ 301, home_url( '/new/' ) ] ];
        $id = $this->post( $this->link( '/old5' ) );
        $this->scan( $id, false );
        $this->same( $this->link( '/old5' ), $this->content( $id ), 'content' );
        $this->same( 'pending', $this->rows( $id )[0]['resolution_status'], 'row status' );
    }

    public function test_pin_manual_resolve_and_change() {
        $id = $this->post( $this->link( '/a' ) . $this->link( '/b' ) );
        $a  = Link_Sentinel_DB::log_link_issue( $id, '/a', '/a2', 302, 'm' );
        $b  = Link_Sentinel_DB::log_link_issue( $id, '/b', '', 404, 'm' );
        $this->same( true, $this->ajax( 'resolve_link', 'link_sentinel_resolve_link_nonce', [ 'id' => $a ] )['success'], 'resolve' );
        $this->same( true, $this->ajax( 'change_link', 'link_sentinel_change_link_nonce', [ 'id' => $b, 'new_url' => '/b2?x=1&y=2' ] )['success'], 'change' );
        $this->same( $this->link( '/a2' ) . $this->link( '/b2?x=1&amp;y=2' ), $this->content( $id ), 'content' );
        $this->same( [ 'resolved', 'resolved' ], array_column( $this->rows( $id ), 'resolution_status' ), 'rows' );
    }

    /* ---------- Working links are never rewritten ---------- */

    public function test_query_string_is_kept() {
        $page = $this->post( 'p', [ 'post_type' => 'page', 'post_name' => 'ls-pricing' ] );
        $this->assert_left_alone( wp_make_link_relative( get_permalink( $page ) ) . '?plan=pro' );
    }

    public function test_page_two_of_paginated_post_is_kept() {
        $id = $this->post( 'one<!--nextpage-->two', [ 'post_name' => 'ls-paged' ] );
        $this->assert_left_alone( wp_make_link_relative( get_permalink( $id ) ) . '2/' );
    }

    public function test_url_ending_in_a_term_slug_is_kept() {
        $term = wp_insert_term( 'LS News', 'category', [ 'slug' => 'ls-news' ] );
        try {
            $this->assert_left_alone( '/events/ls-news' );
        } finally {
            wp_delete_term( $term['term_id'], 'category' );
        }
    }

    public function test_working_url_needing_escaping_is_kept() {
        $this->assert_left_alone( '/my file.pdf' );
    }

    /* ---------- Only fully permanent, on-site redirects are automatic ---------- */

    public function test_offsite_redirect_from_relative_link_keeps_its_host() {
        $this->routes = [ '/go/partner' => [ 301, 'https://partner.example/dp/B0X' ] ];
        $this->assert_queued( '/go/partner', 'https://partner.example/dp/B0X' );
    }

    public function test_offsite_redirect_from_absolute_link_is_queued() {
        $this->routes = [ '/go/abs' => [ 301, 'https://partner.example/dp/B0X' ] ];
        $this->assert_queued( home_url( '/go/abs' ), 'https://partner.example/dp/B0X' );
    }

    public function test_offsite_redirect_to_same_path_is_queued() {
        $this->routes = [ '/about' => [ 301, 'https://partner.example/about' ] ];
        $this->assert_queued( '/about', 'https://partner.example/about' );
    }

    public function test_chain_with_a_temporary_hop_is_queued() {
        $this->routes = [ '/old14' => [ 301, home_url( '/account' ) ], '/account' => [ 302, home_url( '/login' ) ] ];
        $this->assert_queued( '/old14', '/login' );
    }

    public function test_redirect_loop_is_not_applied() {
        $this->routes = [ '/a' => [ 301, home_url( '/b' ) ], '/b' => [ 301, home_url( '/a' ) ] ];
        $id = $this->post( $this->link( '/a' ) );
        $this->scan( $id );
        $this->same( $this->link( '/a' ), $this->content( $id ), 'content' );
    }

    public function test_chain_through_https_upgrade_reaches_the_end() {
        $http  = set_url_scheme( home_url( '/new' ), 'http' );
        $https = set_url_scheme( home_url( '/new' ), 'https' );
        $this->routes = [ '/old16' => [ 301, $http ], '/new' => [ 301, $https ], $https => [ 200 ] ];
        $id = $this->post( $this->link( '/old16' ) );
        $this->scan( $id );
        $this->same( $this->link( '/new' ), $this->content( $id ), 'content' );
    }

    public function test_root_relative_link_on_subdirectory_install() {
        $root = home_url();
        $sub  = static function () use ( $root ) {
            return $root . '/blog';
        };
        add_filter( 'option_home', $sub );
        try {
            // The mock strips home_url(), so these are /blog/old17 and /blog/new.
            $this->routes = [ '/old17' => [ 301, $root . '/blog/new' ] ];
            $id = $this->post( $this->link( '/blog/old17' ) );
            $this->scan( $id );
            $this->same( $this->link( '/blog/new' ), $this->content( $id ), 'content' );
        } finally {
            remove_filter( 'option_home', $sub );
        }
    }

    /* ---------- Replacement touches only the matching href ---------- */

    public function test_replacement_ignores_other_attributes_and_case_variants() {
        $this->same(
            '<a data-href="/a" HREF="/A" >1</a><a HREF="/b">2</a>',
            Link_Sentinel_Scanner::replace_href_value( '<a data-href="/a" HREF="/A" >1</a><a HREF="/a">2</a>', '/a', '/b' ),
            'markup'
        );
    }

    public function test_replacement_leaves_everything_but_links_alone() {
        $rest = '<button onclick="location.href=\'/a\'">b</button>'
            . '<script>location.href = "/a"; var t = \'<a href="/a">\';</script>'
            . '<iframe src="/f"><a href="/a">f</a></iframe><!-- <a href="/a">old</a> --><pre>&lt;a href="/a"&gt;</pre>'
            . '<div data-html=\'<a href="/a">t</a>\'>d</div><a title=\'href="/a"\' href="/z">z</a>';
        $this->same(
            $rest . '<a class="c" href="/b" rel="r">x</a>',
            Link_Sentinel_Scanner::replace_href_value( $rest . '<a class="c" href="/a" rel="r">x</a>', '/a', '/b' ),
            'markup'
        );
    }

    public function test_replacement_handles_every_way_of_writing_the_href() {
        $cases = [
            '<a href=/a?x=1&amp;y=2>1</a>'       => '<a href=/b>1</a>',
            '<a href=" /a?x=1&#038;y=2 ">1</a>'  => '<a href="/b">1</a>',
            "<a\nhref = '/a?x=1&y=2'>1</a>"      => "<a\nhref = '/b'>1</a>",
        ];
        foreach ( $cases as $before => $after ) {
            $this->same( $after, Link_Sentinel_Scanner::replace_href_value( $before, '/a?x=1&y=2', '/b' ), 'markup' );
        }
    }

    public function test_replacement_keeps_the_quotes_of_an_enclosing_shortcode() {
        $this->same(
            '[box text="See <a href=\'/b\'>x</a> or <a href=/b>y</a>"]',
            Link_Sentinel_Scanner::replace_href_value( '[box text="See <a href=\'/a\'>x</a> or <a href=/a>y</a>"]', '/a', '/b' ),
            'markup'
        );
    }

    public function test_link_is_never_blanked() {
        $before = $this->link( '/a' );
        $this->same( $before, Link_Sentinel_Scanner::replace_href_value( $before, '/a', "/caf\xe9/" ), 'markup' );
    }

    public function test_each_trailing_slash_variant_gets_its_own_row() {
        $this->routes = [ '/both/' => [ 302, home_url( '/n1/' ) ], '/both' => [ 302, home_url( '/n2/' ) ] ];
        $id = $this->post( $this->link( '/both/' ) . $this->link( '/both' ) );
        $this->scan( $id );
        $this->same( [ '/both/', '/both' ], array_column( $this->rows( $id ), 'original_url' ), 'rows' );
    }

    public function test_upgrade_rehashes_kept_rows() {
        global $wpdb;
        $id  = $this->post( $this->link( '/kept/' ) );
        $row = Link_Sentinel_DB::log_link_issue( $id, '/kept/', '', 404, 'm' );
        $wpdb->update( $this->table, [ 'url_hash' => md5( '/kept' ) ], [ 'id' => $row ] );
        update_option( 'link_sentinel_db_version', '7' );
        Link_Sentinel_Activator::activate();
        $this->routes = [ '/kept/' => [ 404 ] ];
        $this->scan( $id );
        $this->same( 1, count( $this->rows( $id ) ), 'the kept row must still be recognized' );
    }

    public function test_interrupted_upgrade_keeps_its_progress() {
        global $wpdb;
        $id   = $this->post( 'x' );
        $urls = [ '/done1/', '/done2/', "/zo\u{eb}/", '/old/' ];
        foreach ( $urls as $url ) {
            $row = Link_Sentinel_DB::log_link_issue( $id, $url, '', 404, 'm' );
            if ( 0 !== strpos( $url, '/done' ) ) {
                // Not converted yet: the old hash ignored the trailing slash.
                $wpdb->update( $this->table, [ 'url_hash' => md5( rtrim( $url, '/' ) ) ], [ 'id' => $row ] );
            }
        }
        update_option( 'link_sentinel_db_version', '7' );

        // Die at the second write to the table, as a request timeout might.
        $writes = 0;
        $kill   = function ( $query ) use ( &$writes ) {
            if ( preg_match( '/^UPDATE `?' . $this->table . '\b/', $query ) && ++$writes > 1 ) {
                throw new Link_Sentinel_Test_Die();
            }
            return $query;
        };
        add_filter( 'query', $kill );
        try {
            Link_Sentinel_Activator::activate();
        } catch ( Link_Sentinel_Test_Die $e ) {
            unset( $e );
        }
        remove_filter( 'query', $kill );
        $this->same( [ md5( '/done1/' ), md5( '/done2/' ) ], array_slice( array_column( $this->rows( $id ), 'url_hash' ), 0, 2 ), 'finished rows after an interruption' );

        Link_Sentinel_Activator::activate();
        $this->same( array_map( 'md5', $urls ), array_column( $this->rows( $id ), 'url_hash' ), 'all rows after the retry' );
    }

    public function test_upgrade_works_without_md5_in_the_database() {
        global $wpdb;
        $id  = $this->post( 'x' );
        $row = Link_Sentinel_DB::log_link_issue( $id, '/old/', '', 404, 'm' );
        $wpdb->update( $this->table, [ 'url_hash' => md5( '/old' ) ], [ 'id' => $row ] );
        update_option( 'link_sentinel_db_version', '7' );
        // MySQL returns NULL in FIPS mode, and 9.6 dropped the built-in function.
        $no_md5 = static function ( $query ) {
            return preg_replace( '/\bMD5\((?:[^()]|\([^()]*\))*\)/', 'NULL', $query );
        };
        add_filter( 'query', $no_md5 );
        Link_Sentinel_Activator::activate();
        remove_filter( 'query', $no_md5 );
        $this->same( md5( '/old/' ), $this->rows( $id )[0]['url_hash'], 'hash' );
    }

    public function test_upgrade_is_retried_after_a_failed_write() {
        global $wpdb;
        $id  = $this->post( 'x' );
        $row = Link_Sentinel_DB::log_link_issue( $id, '/old/', '', 404, 'm' );
        $wpdb->update( $this->table, [ 'url_hash' => md5( '/old' ) ], [ 'id' => $row ] );
        update_option( 'link_sentinel_db_version', '7' );
        $fail = function ( $query ) {
            // wpdb reports an empty query as failed.
            return preg_match( '/^UPDATE `?' . $this->table . '\b/', $query ) ? '' : $query;
        };
        add_filter( 'query', $fail );
        Link_Sentinel_Activator::activate();
        remove_filter( 'query', $fail );
        $this->same( '7', get_option( 'link_sentinel_db_version' ), 'version after the failure' );
        ( new Link_Sentinel() )->check_db_version();
        $this->same( md5( '/old/' ), $this->rows( $id )[0]['url_hash'], 'hash after the retry' );
        $this->same( LINKSENTINEL_DB_VERSION, get_option( 'link_sentinel_db_version' ), 'version after the retry' );
    }

    public function test_link_in_a_comment_is_not_reported() {
        $this->routes = [ '/commented' => [ 404 ] ];
        $id = $this->post( '<!-- ' . $this->link( '/commented' ) . ' -->text' );
        $this->scan( $id );
        $this->same( [], $this->rows( $id ), 'rows' );
    }

    public function test_trailing_slash_variant_is_a_different_link() {
        $this->routes = [ '/slash/' => [ 301, home_url( '/new/' ) ] ];
        $id = $this->post( $this->link( '/slash/' ) . $this->link( '/slash' ) );
        $this->scan( $id );
        $this->same( $this->link( '/new/' ) . $this->link( '/slash' ), $this->content( $id ), 'content' );
    }

    /* ---------- Location headers ---------- */

    public function test_query_only_location() {
        $this->routes = [ '/loc-query' => [ 301, '?v=2' ] ];
        $id = $this->post( $this->link( '/loc-query' ) );
        $this->scan( $id );
        $this->same( $this->link( '/loc-query?v=2' ), $this->content( $id ), 'content' );
    }

    public function test_path_relative_location() {
        $this->routes = [ '/loc/dir/' => [ 301, 'c' ] ];
        $id = $this->post( $this->link( '/loc/dir/' ) );
        $this->scan( $id );
        $this->same( $this->link( '/loc/dir/c' ), $this->content( $id ), 'content' );
    }

    public function test_uppercase_scheme_location_is_offsite() {
        $this->routes = [ '/loc-upper' => [ 301, 'HTTPS://partner.example/x' ] ];
        $id = $this->post( $this->link( '/loc-upper' ) );
        $this->scan( $id );
        $this->same( $this->link( '/loc-upper' ), $this->content( $id ), 'content' );
        $this->same( 'https://partner.example/x', strtolower( $this->rows( $id )[0]['final_url'] ), 'destination' );
    }

    public function test_protocol_relative_location_is_offsite() {
        $scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
        $this->routes = [ '/loc-proto' => [ 301, '//partner.example/x' ] ];
        $this->assert_queued( '/loc-proto', $scheme . '://partner.example/x' );
    }

    public function test_location_without_a_path_is_the_front_page() {
        $scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
        $this->routes = [ '/loc-bare' => [ 301, '//partner.example' ], '/loc-bareq' => [ 301, '//partner.example?a=1' ] ];
        $this->assert_queued( '/loc-bare', $scheme . '://partner.example/' );
        $this->assert_queued( '/loc-bareq', $scheme . '://partner.example/?a=1' );
    }

    public function test_non_ascii_location_is_encoded() {
        $this->routes = [ '/loc-latin' => [ 301, "/caf\xe9/" ] ];
        $id = $this->post( $this->link( '/loc-latin' ) );
        $this->scan( $id );
        $this->same( $this->link( '/caf%E9/' ), $this->content( $id ), 'content' );
    }

    public function test_redirect_without_an_end_has_no_destination_to_apply() {
        $this->routes = [ '/loop-a' => [ 302, home_url( '/loop-b' ) ], '/loop-b' => [ 302, home_url( '/loop-a' ) ] ];
        for ( $i = 0; $i < 12; $i++ ) {
            $this->routes[ "/long$i" ] = [ 301, home_url( '/long' . ( $i + 1 ) ) ];
        }
        $this->assert_queued( '/loop-a', '' );
        $this->assert_queued( '/long0', '' );
    }

    /* ---------- Links that cannot be replaced ---------- */

    /** The parser finds this link, but the stray quote keeps the replacer from matching it. */
    private function unmatchable( $href ) {
        return '<a title=a"b href="' . $href . '">x</a>';
    }

    public function test_unreplaceable_permanent_redirect_is_queued() {
        $this->routes = [ '/stray' => [ 301, home_url( '/new' ) ] ];
        $id = $this->post( $this->unmatchable( '/stray' ) );
        $this->scan( $id );
        $this->scan( $id );
        $this->same( [ 'pending' ], array_column( $this->rows( $id ), 'resolution_status' ), 'rows' );
    }

    public function test_unreplaceable_link_is_not_reported_as_resolved() {
        $id  = $this->post( $this->unmatchable( '/a' ) );
        $row = Link_Sentinel_DB::log_link_issue( $id, '/a', '/a2', 302, 'm' );
        $one    = $this->ajax( 'resolve_link', 'link_sentinel_resolve_link_nonce', [ 'id' => $row ] );
        $change = $this->ajax( 'change_link', 'link_sentinel_change_link_nonce', [ 'id' => $row, 'new_url' => '/z' ] );
        $all    = $this->ajax( 'resolve_all', 'link_sentinel_resolve_all_nonce' );
        $this->same( [ false, false, false ], [ $one['success'], $change['success'], $all['success'] ], 'responses' );
        $this->same( 'pending', $this->rows( $id )[0]['resolution_status'], 'row status' );
    }

    public function test_partly_fixed_link_stays_pending() {
        $this->routes = [ '/partly' => [ 301, home_url( '/new' ) ] ];
        $before = $this->link( '/partly' ) . $this->unmatchable( '/partly' );
        $after  = $this->link( '/new' ) . $this->unmatchable( '/partly' );
        $ways   = [
            'scan'         => function ( $id ) {
                $this->scan( $id );
            },
            'resolve_link' => function ( $id, $row ) {
                $this->ajax( 'resolve_link', 'link_sentinel_resolve_link_nonce', [ 'id' => $row ] );
            },
            'change_link'  => function ( $id, $row ) {
                $this->ajax( 'change_link', 'link_sentinel_change_link_nonce', [ 'id' => $row, 'new_url' => '/new' ] );
            },
            'resolve_all'  => function () {
                $this->ajax( 'resolve_all', 'link_sentinel_resolve_all_nonce' );
            },
        ];
        foreach ( $ways as $name => $fix ) {
            $id  = $this->post( $before );
            $row = 'scan' === $name ? 0 : Link_Sentinel_DB::log_link_issue( $id, '/partly', '/new', 301, 'm' );
            $fix( $id, $row );
            $this->same( $after, $this->content( $id ), "$name: content" );
            $this->same( [ 'pending' ], array_column( $this->rows( $id ), 'resolution_status' ), "$name: rows" );
        }
    }

    public function test_resolving_one_row_fixes_every_copy_of_the_link() {
        // There is one row per post and link, so a copy left behind would never be shown again.
        $id  = $this->post( $this->link( '/a' ) . $this->link( '/a' ) . $this->link( '/b' ) . $this->link( '/b' ) );
        $a   = Link_Sentinel_DB::log_link_issue( $id, '/a', '/a2', 302, 'm' );
        $b   = Link_Sentinel_DB::log_link_issue( $id, '/b', '', 404, 'm' );
        $this->ajax( 'resolve_link', 'link_sentinel_resolve_link_nonce', [ 'id' => $a ] );
        $this->ajax( 'change_link', 'link_sentinel_change_link_nonce', [ 'id' => $b, 'new_url' => '/b2' ] );
        $this->same( str_repeat( $this->link( '/a2' ), 2 ) . str_repeat( $this->link( '/b2' ), 2 ), $this->content( $id ), 'content' );
    }

    public function test_pin_link_removed_from_post_is_resolved() {
        $id  = $this->post( $this->link( '/other' ) );
        $one = Link_Sentinel_DB::log_link_issue( $id, '/a', '/a2', 302, 'm' );
        Link_Sentinel_DB::log_link_issue( $id, '/b', '/b2', 302, 'm' );
        $this->same( true, $this->ajax( 'resolve_link', 'link_sentinel_resolve_link_nonce', [ 'id' => $one ] )['success'], 'resolve' );
        $this->same( true, $this->ajax( 'resolve_all', 'link_sentinel_resolve_all_nonce' )['data']['done'], 'done' );
        $this->same( [ 'resolved', 'resolved' ], array_column( $this->rows( $id ), 'resolution_status' ), 'rows' );
    }

    public function test_stuck_rows_do_not_block_the_rest_of_resolve_all() {
        $batch = Link_Sentinel_Scanner::get_resolve_all_preferences()['batch'];
        for ( $i = 0; $i <= $batch; $i++ ) {
            Link_Sentinel_DB::log_link_issue( $this->post( $this->unmatchable( '/a' ) ), '/a', '/a2', 302, 'm' );
        }
        $good = $this->post( $this->link( '/ok' ) );
        Link_Sentinel_DB::log_link_issue( $good, '/ok', '/ok2', 302, 'm' );
        $this->ajax( 'resolve_all', 'link_sentinel_resolve_all_nonce' );
        $this->same( $this->link( '/ok2' ), $this->content( $good ), 'content' );
        $this->same( false, $this->ajax( 'resolve_all', 'link_sentinel_resolve_all_nonce' )['success'], 'must stop, not loop' );
    }

    /* ---------- Saving ---------- */

    public function test_save_without_a_user_keeps_embeds_and_can_be_undone() {
        $rest = '<iframe src="https://video.example/1"></iframe><form action="/s"><input name="q"></form><script>track("\\\\d")</script>';
        $this->routes = [ '/old19' => [ 301, home_url( '/new' ) ] ];
        kses_remove_filters();
        $id = $this->post( $this->link( '/old19' ) . $rest );
        foreach ( wp_get_post_revisions( $id ) as $revision ) {
            wp_delete_post_revision( $revision->ID );
        }
        wp_set_current_user( 0 );
        kses_init_filters();
        try {
            $this->scan( $id );
            $filtered = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
        } finally {
            kses_remove_filters();
        }
        $this->same( $this->link( '/new' ) . $rest, $this->content( $id ), 'content' );
        $this->same( 10, $filtered, 'kses must be switched back on' );
        $saved = array_values( wp_list_pluck( wp_get_post_revisions( $id, [ 'order' => 'ASC' ] ), 'post_content' ) );
        sort( $saved );
        $this->same( [ $this->link( '/new' ) . $rest, $this->link( '/old19' ) . $rest ], $saved, 'revisions before and after' );
    }

    public function test_save_keeps_modified_date_and_skips_save_post() {
        global $wpdb;
        $this->routes = [ '/old20' => [ 301, home_url( '/new' ) ] ];
        $id   = $this->post( $this->link( '/old20' ) );
        $date = '2020-01-02 03:04:05';
        $wpdb->update( $wpdb->posts, [ 'post_modified' => $date, 'post_modified_gmt' => $date ], [ 'ID' => $id ] );
        clean_post_cache( $id );
        $fired = 0;
        $count = static function ( $post_id ) use ( &$fired, $id ) {
            $fired += (int) ( $post_id === $id );
        };
        add_action( 'save_post', $count );
        $this->scan( $id );
        remove_action( 'save_post', $count );
        $this->same( $this->link( '/new' ), $this->content( $id ), 'content' );
        $this->same( $date, get_post( $id )->post_modified, 'modified date' );
        $this->same( 0, $fired, 'save_post calls' );
    }

    public function test_scheduled_scan_does_not_overwrite_a_concurrent_edit() {
        global $wpdb;
        $this->routes = [ '/old21' => [ 301, home_url( '/new' ) ] ];
        $id       = $this->post( $this->link( '/old21' ) );
        $settings = get_option( 'link_sentinel_settings' );
        update_option( 'link_sentinel_settings', [ 'auto_resolve_permanent' => 1 ] + $settings );
        // Same second, so only the content differs.
        $this->on_request = static function () use ( $wpdb, $id ) {
            $wpdb->update( $wpdb->posts, [ 'post_content' => 'EDITOR' ], [ 'ID' => $id ] );
        };
        try {
            Link_Sentinel_Scanner::run_automatic_scan();
        } finally {
            update_option( 'link_sentinel_settings', $settings );
        }
        $this->same( 'EDITOR', $this->content( $id ), 'content' );
        $this->same( [], $this->rows( $id ), 'nothing was fixed, so nothing may be logged as fixed' );
    }

    public function test_edit_landing_just_before_the_write_is_kept() {
        global $wpdb;
        // The second edit differs only in letter case, which MySQL's default
        // collations treat as equal.
        foreach ( [ 'EDITOR', $this->link( '/a' ) . 'TITLE' ] as $edited ) {
            $id   = $this->post( $this->link( '/a' ) . 'title' );
            // This filter runs after the freshness check and before the write.
            $edit = static function ( $preserve ) use ( $wpdb, $id, $edited ) {
                $wpdb->update( $wpdb->posts, [ 'post_content' => $edited ], [ 'ID' => $id ] );
                return $preserve;
            };
            add_filter( 'link_sentinel_preserve_post_modified', $edit );
            $saved = Link_Sentinel_Scanner::commit_post_content( get_post( $id ), 'x' );
            remove_filter( 'link_sentinel_preserve_post_modified', $edit );
            $this->same( [ false, $edited ], [ $saved, $this->content( $id ) ], 'result and content' );
        }
    }

    public function test_pin_non_ascii_content_is_saved() {
        $rest = "<p>Zo\u{eb} \u{1f600} 100% \\d 'q'</p>";
        $id   = $this->post( $this->link( '/a' ) . $rest );
        $this->same( true, Link_Sentinel_Scanner::commit_post_content( get_post( $id ), $this->link( '/b' ) . $rest ), 'saved' );
        $this->same( $this->link( '/b' ) . $rest, $this->content( $id ), 'content' );
    }

    public function test_modified_date_can_be_updated_with_the_filter() {
        global $wpdb;
        $id = $this->post( $this->link( '/a' ) );
        $wpdb->update( $wpdb->posts, [ 'post_modified' => '2020-01-02 03:04:05' ], [ 'ID' => $id ] );
        clean_post_cache( $id );
        add_filter( 'link_sentinel_preserve_post_modified', '__return_false' );
        Link_Sentinel_Scanner::commit_post_content( get_post( $id ), 'x' );
        remove_filter( 'link_sentinel_preserve_post_modified', '__return_false' );
        $this->same( current_time( 'Y-m-d' ), substr( get_post( $id )->post_modified, 0, 10 ), 'modified date' );
    }

    public function test_failed_save_is_not_reported_as_resolved() {
        global $wpdb;
        $id     = $this->post( $this->link( '/a' ) );
        $row    = Link_Sentinel_DB::log_link_issue( $id, '/a', '/a2', 302, 'm' );
        $break  = static function ( $query ) use ( $wpdb, $id ) {
            return 0 === strpos( $query, "UPDATE `{$wpdb->posts}`" ) ? "SELECT 1 FROM {$wpdb->posts} WHERE 1=0" : $query;
        };
        add_filter( 'query', $break );
        $one    = $this->ajax( 'resolve_link', 'link_sentinel_resolve_link_nonce', [ 'id' => $row ] );
        $change = $this->ajax( 'change_link', 'link_sentinel_change_link_nonce', [ 'id' => $row, 'new_url' => '/z' ] );
        $all    = $this->ajax( 'resolve_all', 'link_sentinel_resolve_all_nonce' );
        remove_filter( 'query', $break );
        $this->same( [ false, false, false ], [ $one['success'], $change['success'], $all['success'] ], 'responses' );
        $this->same( 'pending', $this->rows( $id )[0]['resolution_status'], 'row status' );
    }

    public function test_resolve_all_finishes_when_a_post_was_deleted() {
        Link_Sentinel_DB::log_link_issue( 99999991, '/a', '/a2', 302, 'm' );
        $this->posts[] = 99999991;
        $result = $this->ajax( 'resolve_all', 'link_sentinel_resolve_all_nonce' );
        $this->same( true, $result['data']['done'], 'done' );
    }

    /* ---------- Upgrade ---------- */

    public function test_upgrade_discards_untrusted_pending_redirects_only() {
        $id = $this->post( 'x' );
        Link_Sentinel_DB::log_link_issue( $id, '/p?x=1', '/p', 301, 'm' );
        Link_Sentinel_DB::log_link_issue( $id, '/gone', '', 404, 'm' );
        Link_Sentinel_DB::log_link_issue( $id, '/done', '/d', 301, 'm', 'resolved' );
        update_option( 'link_sentinel_db_version', '7' );
        ( new Link_Sentinel() )->check_db_version();
        $this->same( [ '/gone', '/done' ], array_column( $this->rows( $id ), 'original_url' ), 'rows kept' );
        Link_Sentinel_DB::log_link_issue( $id, '/p?x=1', '/p', 301, 'm' );
        ( new Link_Sentinel() )->check_db_version();
        Link_Sentinel_Activator::activate();
        $this->same( 3, count( $this->rows( $id ) ), 'later activations must not delete rows' );
    }

    public function test_reinstall_over_a_kept_table_discards_untrusted_rows() {
        $id = $this->post( 'x' );
        Link_Sentinel_DB::log_link_issue( $id, '/p?x=1', '/p', 301, 'm' );
        delete_option( 'link_sentinel_db_version' ); // Uninstalling does this but keeps the table.
        Link_Sentinel_Activator::activate();
        $this->same( [], $this->rows( $id ), 'rows' );
    }

    public function test_verdicts_cached_by_older_versions_are_ignored() {
        set_transient( 'link_sentinel_resolve_' . md5( '/p?x=1' ), [ 'final_url' => '/p', 'status_code' => 200, 'status_message' => '', 'first_hop_code' => 301, 'is_permanent' => true, 'origin' => 'canonical' ], 60 );
        $id = $this->post( $this->link( '/p?x=1' ) );
        $this->scan( $id );
        delete_transient( 'link_sentinel_resolve_' . md5( '/p?x=1' ) );
        $this->same( $this->link( '/p?x=1' ), $this->content( $id ), 'content' );
    }

    private function reset() {
        global $wpdb;
        foreach ( $this->posts as $id ) {
            $wpdb->delete( $this->table, [ 'post_id' => $id ] );
            wp_delete_post( $id, true );
        }
        $this->posts      = [];
        $this->routes     = [];
        $this->on_request = null;
        // Verdicts are also memoized per process, so each test that scans must
        // use its own URL (hence /old1, /old2, ...).
        $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%link_sentinel_resolve_%'" );
        wp_cache_flush();
        // Changing the current user can switch content filtering on.
        kses_remove_filters();
    }

    public function run( $only = '' ) {
        global $wp_rewrite;
        $wp_rewrite->set_permalink_structure( '/%postname%/' );
        $wp_rewrite->flush_rules( false );
        $ran = 0;
        foreach ( get_class_methods( $this ) as $method ) {
            if ( 0 !== strpos( $method, 'test_' ) || ( $only && false === strpos( $method, $only ) ) ) {
                continue;
            }
            $ran++;
            try {
                $this->$method();
                echo "ok    $method\n";
            } catch ( Throwable $e ) {
                $this->failures[] = $method;
                echo "FAIL  $method\n      {$e->getMessage()}\n";
            }
            $this->reset();
        }
        echo "\n$ran tests, " . count( $this->failures ) . " failed\n";
        if ( ! $ran || $this->failures ) {
            WP_CLI::halt( 1 );
        }
    }
}

( new Link_Sentinel_Tests() )->run( $args[1] ?? '' );
