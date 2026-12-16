<?php
declare(strict_types=1);

use TribuneDesk\WordPress\Activator;
use TribuneDesk\WordPress\CmsApiClient;
use TribuneDesk\WordPress\PostWriter;
use TribuneDesk\WordPress\PublishNotifier;
use TribuneDesk\WordPress\RestEndpoint;
use TribuneDesk\WordPress\SocialQueueFlag;

/**
 * 2.9.0: a delivery's `social_queue_exclude` (contract 3.10.0-draft) is stored in the configured
 * "do not publish on Facebook" field, before the save that publishes the post, and is not
 * reported back a second time (spec HF 2026-12-16 "Wtyczka 2.9.0", "Brak pętli i odbicia").
 */
class Test_Social_Queue_Flag_Delivery extends WP_UnitTestCase
{
    private const UUID_A = '21111111-1111-4111-8111-111111111111';
    private const UUID_B = '22222222-2222-4222-8222-222222222222';
    private const KEY    = 'exclude_facebook_rss';

    /** @var list<array{url: string, args: array}> link-back requests to Tribune Desk */
    private array $reports = [];

    public function set_up(): void
    {
        parent::set_up();
        $author = self::factory()->user->create(['role' => 'editor']);
        update_option(RestEndpoint::OPTION_SIGNING_SECRET, TRIBUNE_DESK_TESTS_SIGNING_SECRET);
        update_option(RestEndpoint::OPTION_DEFAULT_AUTHOR, $author);
        update_option(Activator::OPTION_INSTALL_USER, $author);
        Activator::activate();
        do_action('rest_api_init');
        update_option(CmsApiClient::OPTION_TOKEN, 'tdcms_testtoken');
        update_option(SocialQueueFlag::OPTION, self::KEY);
        SocialQueueFlag::reset();
        $this->reports = [];
        _set_cron_array([]);
        add_filter('pre_http_request', [$this, 'fake_http'], 10, 3);
    }

    public function tear_down(): void
    {
        remove_filter('pre_http_request', [$this, 'fake_http'], 10);
        SocialQueueFlag::reset();
        _set_cron_array([]);
        parent::tear_down();
    }

    /** @param false|array|WP_Error $preempt */
    public function fake_http($preempt, array $args, string $url)
    {
        $results = [];
        if (str_ends_with($url, '/v3/cms/articles/published')) {
            $this->reports[] = ['url' => $url, 'args' => $args];
            $body = json_decode((string) ($args['body'] ?? ''), true);
            foreach (($body['items'] ?? []) as $item) {
                $results[] = ['article_id' => $item['article_id'], 'status' => 'ok'];
            }
        }

        return [
            'headers'  => [],
            'body'     => wp_json_encode(['results' => $results]),
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies'  => [],
            'filename' => null,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed> the answer to the delivery
     */
    private function deliver(string $uuid, array $extra = [], string $sent_at = '2026-12-16T10:00:00+00:00'): array
    {
        $body = ['article_id' => $uuid, 'topic' => 't', 'title' => 'Title', 'html' => '<p>x</p>', 'sent_at' => $sent_at] + $extra;
        $req  = new WP_REST_Request('POST', '/' . RestEndpoint::NAMESPACE . RestEndpoint::ROUTE);
        $req->set_body((string) wp_json_encode($body));
        $req->set_header('Content-Type', 'application/json');
        tribune_desk_tests_sign($req);
        $res = rest_do_request($req);
        $this->assertSame(200, $res->get_status(), (string) wp_json_encode($res->get_data()));

        return $res->get_data();
    }

    private function post_of(string $uuid): WP_Post
    {
        $post = PostWriter::find_by_article_id($uuid);
        $this->assertInstanceOf(WP_Post::class, $post);

        return $post;
    }

    /** @return mixed the raw field of the post; '' when it is absent */
    private function field_of(string $uuid)
    {
        return get_post_meta($this->post_of($uuid)->ID, self::KEY, true);
    }

    /** @return array<string, mixed> the only item of report $index */
    private function reported_item(int $index = 0): array
    {
        $this->assertArrayHasKey($index, $this->reports, 'Expected a link back.');
        $items = json_decode((string) $this->reports[$index]['args']['body'], true)['items'] ?? [];
        $this->assertCount(1, $items);

        return $items[0];
    }

    public function test_from_delivery(): void
    {
        $this->assertSame('1', SocialQueueFlag::from_delivery(['social_queue_exclude' => true]));
        $this->assertSame('0', SocialQueueFlag::from_delivery(['social_queue_exclude' => false]));
        $this->assertNull(SocialQueueFlag::from_delivery([]));
        $this->assertNull(SocialQueueFlag::from_delivery(['social_queue_exclude' => null]));
        $this->assertNull(SocialQueueFlag::from_delivery(['social_queue_exclude' => 1]));
        $this->assertNull(SocialQueueFlag::from_delivery(['social_queue_exclude' => 'true']));
        update_option(SocialQueueFlag::OPTION, '');
        $this->assertNull(SocialQueueFlag::from_delivery(['social_queue_exclude' => true]));
    }

    public function test_new_post_saves_flag(): void
    {
        $this->deliver(self::UUID_A, ['social_queue_exclude' => true]);
        $this->deliver(self::UUID_B, ['social_queue_exclude' => false]);

        $this->assertSame('1', $this->field_of(self::UUID_A));
        $this->assertSame('0', $this->field_of(self::UUID_B));
        $this->assertSame('draft', $this->post_of(self::UUID_A)->post_status);
    }

    public function test_draft_update_saves_flag(): void
    {
        $this->deliver(self::UUID_A, ['social_queue_exclude' => false]);

        $this->deliver(self::UUID_A, ['social_queue_exclude' => true], '2026-12-16T11:00:00+00:00');

        $this->assertSame('1', $this->field_of(self::UUID_A));
    }

    public function test_no_key_ignores_field(): void
    {
        update_option(SocialQueueFlag::OPTION, '');

        $answer = $this->deliver(self::UUID_A, ['social_queue_exclude' => true, 'publication' => ['mode' => 'publish']]);

        $this->assertFalse(metadata_exists('post', $this->post_of(self::UUID_A)->ID, self::KEY));
        $this->assertArrayNotHasKey('social_queue_exclude', $answer);
    }

    public function test_non_bool_ignored(): void
    {
        $this->deliver(self::UUID_A, ['social_queue_exclude' => 'yes']);
        $this->assertSame('', $this->field_of(self::UUID_A), 'A new post gets no field.');

        update_post_meta($this->post_of(self::UUID_A)->ID, self::KEY, '1');
        $sent_at = 11;
        foreach (['0', 0, null, 'false'] as $value) {
            $this->deliver(self::UUID_A, ['social_queue_exclude' => $value], "2026-12-16T{$sent_at}:00:00+00:00");
            $sent_at++;
            $this->assertSame('1', $this->field_of(self::UUID_A), 'value ' . var_export($value, true));
        }
        $this->deliver(self::UUID_A, [], "2026-12-16T{$sent_at}:00:00+00:00");
        $this->assertSame('1', $this->field_of(self::UUID_A), 'A delivery without the field leaves it alone.');
    }

    public function test_publish_now_reports_new_flag(): void
    {
        $answer = $this->deliver(self::UUID_A, ['social_queue_exclude' => true, 'publication' => ['mode' => 'publish']]);

        $this->assertSame('publish', $this->post_of(self::UUID_A)->post_status);
        $this->assertCount(1, $this->reports);
        $this->assertSame(self::UUID_A, $this->reported_item()['article_id']);
        $this->assertTrue($this->reported_item()['social_queue_exclude']);
        $this->assertTrue($answer['social_queue_exclude']);
    }

    public function test_draft_published_by_a_new_send_reports_new_flag(): void
    {
        $this->deliver(self::UUID_A, ['social_queue_exclude' => false]);
        $this->assertCount(0, $this->reports);

        $answer = $this->deliver(
            self::UUID_A,
            ['social_queue_exclude' => true, 'publication' => ['mode' => 'publish']],
            '2026-12-16T11:00:00+00:00'
        );

        $this->assertSame('publish', $this->post_of(self::UUID_A)->post_status);
        $this->assertCount(1, $this->reports);
        $this->assertTrue($this->reported_item()['social_queue_exclude']);
        $this->assertTrue($answer['social_queue_exclude']);
    }

    public function test_older_send_does_not_save(): void
    {
        $this->deliver(self::UUID_A, ['social_queue_exclude' => false], '2026-12-16T11:00:00+00:00');

        $answer = $this->deliver(self::UUID_A, ['social_queue_exclude' => true], '2026-12-16T10:00:00+00:00');

        $this->assertSame('0', $this->field_of(self::UUID_A));
        // SkippedOlderSend answers `updated`: the contract knows no status for it (WriteResult::answer).
        $this->assertSame('updated', $answer['status']);
    }

    public function test_scheduled_post_stores_flag_and_cron_publication_reports_it(): void
    {
        // The Styl.fm routine: flag set in Tribune Desk, article scheduled for later.
        $at = gmdate('Y-m-d\\TH:i:s\\Z', time() + DAY_IN_SECONDS);
        $this->deliver(self::UUID_A, ['social_queue_exclude' => true, 'publication' => ['mode' => 'schedule', 'at' => $at]]);
        PublishNotifier::flush_pending();

        $post = $this->post_of(self::UUID_A);
        $this->assertSame('future', $post->post_status);
        $this->assertSame('1', $this->field_of(self::UUID_A));
        $this->assertCount(0, $this->reports, 'A scheduled post is not reported yet.');

        wp_publish_post($post->ID); // what WP-Cron does at the scheduled time
        PublishNotifier::flush_pending();

        $this->assertCount(1, $this->reports);
        $this->assertTrue($this->reported_item()['social_queue_exclude']);
    }

    public function test_already_published_saves_and_answers(): void
    {
        $this->deliver(self::UUID_A, ['social_queue_exclude' => false, 'publication' => ['mode' => 'publish']]);
        $this->assertSame('0', $this->field_of(self::UUID_A));

        $answer = $this->deliver(self::UUID_A, ['social_queue_exclude' => true], '2026-12-16T11:00:00+00:00');

        $this->assertSame('skipped_already_published', $answer['status']);
        $this->assertSame('1', $this->field_of(self::UUID_A));
        $this->assertTrue($answer['social_queue_exclude']);
    }

    public function test_delivery_write_does_not_trigger_extra_report(): void
    {
        // A post published at once: one link back, from inside the save, none at shutdown.
        $this->deliver(self::UUID_A, ['social_queue_exclude' => true, 'publication' => ['mode' => 'publish']]);
        PublishNotifier::flush_pending();
        $this->assertCount(1, $this->reports);

        // A published post whose field a later send changes: the answer carries the value,
        // the meta hooks report nothing at shutdown.
        $this->reports = [];
        $this->deliver(self::UUID_A, ['social_queue_exclude' => false], '2026-12-16T11:00:00+00:00');
        PublishNotifier::flush_pending();
        $this->assertSame('0', $this->field_of(self::UUID_A));
        $this->assertCount(0, $this->reports);

        // A change made in WordPress afterwards is still reported (Brak pętli i odbicia).
        update_post_meta($this->post_of(self::UUID_A)->ID, self::KEY, '1');
        PublishNotifier::flush_pending();
        $this->assertCount(1, $this->reports);
        $this->assertTrue($this->reported_item()['social_queue_exclude']);
    }
}
