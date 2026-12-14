<?php

declare(strict_types=1);

namespace Blink\WC\Tests\Integration\Orders;

use Blink\WC\Admin\GlobalSettings;
use Blink\WC\Helpers\OrderStates;
use Blink\WC\Orders\OrderStatusApplier;
use Blink\WC\Tests\Support\IntegrationTestCase;

/**
 * The one class the custodial and non-custodial paths share.
 *
 * Its custodial behaviour was moved here unchanged, so these tests double as
 * the regression net for that move.
 */
final class OrderStatusApplierTest extends IntegrationTestCase {
  private OrderStatusApplier $applier;

  public function set_up() {
    parent::set_up();
    $this->applier = new OrderStatusApplier();
  }

  public function test_paid_moves_the_order_to_the_mapped_state(): void {
    $order = $this->makeOrder();

    $result = $this->applier->apply($order, 'PAID', 'webhook');

    $this->assertSame('PAID', $result);
    $this->assertSame('processing', $this->reload($order)->get_status());
  }

  public function test_paid_adds_an_order_note_naming_its_source(): void {
    $order = $this->makeOrder();

    $this->applier->apply($order, 'PAID', 'webhook');

    $this->assertSame(1, $this->countNotesContaining($order, 'settled (via webhook)'));
  }

  /**
   * The money moved and cannot be sent back automatically, so the order has to
   * reflect it. What the merchant is not told automatically is whether the
   * goods are still there.
   */
  public function test_paying_a_cancelled_order_credits_it_and_flags_the_stock(): void {
    $order = $this->makeOrder();
    $order->update_status('cancelled');

    $this->applier->apply($order, 'PAID', 'scheduler');

    $this->assertSame('processing', $this->reload($order)->get_status());
    $this->assertSame(
      1,
      $this->countNotesContaining($order, 'arrived after the order was cancelled')
    );
  }

  /**
   * A paid notification can be delivered more than once. Once the merchant
   * has refunded or cancelled an order that was already paid, a repeat must
   * not move it back to the paid status.
   *
   * @dataProvider closedStatuses
   */
  public function test_a_repeated_paid_does_not_reopen_a_paid_then_closed_order(
    string $closedStatus
  ): void {
    $order = $this->makeOrder();
    $this->applier->apply($order, 'PAID', 'webhook');
    $order = $this->reload($order);
    $order->update_status($closedStatus);

    $result = $this->applier->apply($order, 'PAID', 'webhook');

    $this->assertSame('PAID', $result);
    $this->assertSame($closedStatus, $this->reload($order)->get_status());
    $this->assertSame(1, $this->countNotesContaining($order, 'settled (via webhook)'));
    $this->assertSame(1, $this->countNotesContaining($order, 'already paid'));
    $this->assertSame(
      0,
      $this->countNotesContaining($order, 'no record of a Blink payment')
    );
    $this->assertSame(
      0,
      $this->countNotesContaining($order, 'arrived after the order was cancelled')
    );
  }

  /** @return array<string,array{string}> */
  public static function closedStatuses(): array {
    return [
      'refunded' => ['refunded'],
      'cancelled' => ['cancelled']
    ];
  }

  /**
   * Orders paid before the plugin recorded its own paid marker still carry
   * WooCommerce's payment date, which is enough to recognise them. The same
   * date is set when another gateway or the merchant marked the order paid, so
   * the note asks the merchant to check Blink rather than calling it a repeat.
   */
  public function test_an_order_paid_without_the_marker_is_not_reopened(): void {
    $order = $this->makeOrder();
    $order->set_date_paid(self::NOW);
    $order->set_status('refunded');
    $order->save();

    $this->applier->apply($order, 'PAID', 'webhook');

    $this->assertSame('refunded', $this->reload($order)->get_status());
    $this->assertSame(
      1,
      $this->countNotesContaining($order, 'no record of a Blink payment')
    );
    $this->assertSame(1, $this->countNotesContaining($order, 'Check Blink'));
    $this->assertSame(0, $this->countNotesContaining($order, 'already paid'));
  }

  public function test_repeated_polls_of_a_paid_then_closed_order_add_one_note(): void {
    $order = $this->makeOrder();
    $this->applier->apply($order, 'PAID', 'blink', true);
    $order = $this->reload($order);
    $order->update_status('refunded');

    for ($i = 0; $i < 5; $i++) {
      $this->applier->apply($order, 'PAID', 'blink', true);
    }

    $this->assertSame('refunded', $this->reload($order)->get_status());
    $this->assertSame(1, $this->countNotesContaining($order, 'already paid'));
  }

  public function test_paying_a_pending_order_does_not_mention_cancellation(): void {
    $order = $this->makeOrder();

    $this->applier->apply($order, 'PAID', 'scheduler');

    $this->assertSame(
      0,
      $this->countNotesContaining($order, 'arrived after the order was cancelled')
    );
  }

  public function test_expired_moves_the_order_to_the_mapped_state(): void {
    $order = $this->makeOrder();

    $result = $this->applier->apply($order, 'EXPIRED', 'scheduler');

    $this->assertSame('EXPIRED', $result);
    $this->assertSame('cancelled', $this->reload($order)->get_status());
    $this->assertSame(1, $this->countNotesContaining($order, 'expired (via scheduler)'));
  }

  public function test_pending_changes_nothing(): void {
    $order = $this->makeOrder();

    $result = $this->applier->apply($order, 'PENDING', 'webhook');

    $this->assertSame('PENDING', $result);
    $this->assertSame('pending', $this->reload($order)->get_status());
    $this->assertSame([], $this->noteContents($order));
  }

  public function test_review_holds_the_order_and_explains_why(): void {
    $order = $this->makeOrder();

    $result = $this->applier->apply($order, 'REVIEW', 'scheduler');

    $this->assertSame('REVIEW', $result);
    $this->assertSame('on-hold', $this->reload($order)->get_status());
    $this->assertSame(1, $this->countNotesContaining($order, 'total changed'));
  }

  public function test_a_merchant_mapping_of_ignore_leaves_the_status_alone(): void {
    update_option('blink_order_states', [
      OrderStates::PAID => OrderStates::IGNORE,
      OrderStates::EXPIRED => OrderStates::IGNORE
    ]);
    $order = $this->makeOrder();

    $this->applier->apply($order, 'PAID', 'webhook');

    $this->assertSame('pending', $this->reload($order)->get_status());
    $this->assertSame(
      1,
      $this->countNotesContaining($order, 'settled'),
      'the note is still added'
    );
  }

  public function test_a_custom_mapping_is_honoured(): void {
    update_option('blink_order_states', [
      OrderStates::PAID => 'completed',
      OrderStates::EXPIRED => 'failed'
    ]);
    $order = $this->makeOrder();

    $this->applier->apply($order, 'PAID', 'webhook');

    $this->assertSame('completed', $this->reload($order)->get_status());
  }

  // ------------------------------------------------------------ protection

  /**
   * The settings page has always shown this option ticked by default, but the
   * code read an unsaved option as "no". A shop configured before the option
   * existed, or that never saved the settings page, was unprotected while the
   * screen said otherwise.
   */
  public function test_protection_is_on_when_the_option_was_never_saved(): void {
    delete_option('blink_protect_order_status');
    $order = $this->makeOrder();
    $order->set_status('processing');
    $order->save();

    $this->assertTrue($this->applier->isProtected($order));
  }

  public function test_a_stored_no_still_turns_protection_off(): void {
    update_option('blink_protect_order_status', 'no');
    $order = $this->makeOrder();
    $order->set_status('processing');
    $order->save();

    $this->assertFalse($this->applier->isProtected($order));
  }

  /** The two used to disagree; this fails if either side drifts again. */
  public function test_the_settings_page_default_matches_the_applied_default(): void {
    update_option('blink_account_type', 'custodial');
    delete_option('blink_api_key');
    delete_option('blink_protect_order_status');
    $field = (new GlobalSettings())->getGlobalSettings()['protect_orders'];
    $order = $this->makeOrder();
    $order->set_status('processing');
    $order->save();

    $this->assertSame('blink_protect_order_status', $field['id']);
    $this->assertSame($field['default'] === 'yes', $this->applier->isProtected($order));
  }

  public function test_a_protected_order_in_progress_is_not_touched(): void {
    update_option('blink_protect_order_status', 'yes');
    $order = $this->makeOrder();
    $order->set_status('processing');
    $order->save();

    $result = $this->applier->apply($order, 'EXPIRED', 'webhook');

    $this->assertSame('PENDING', $result);
    $this->assertSame('processing', $this->reload($order)->get_status());
    $this->assertSame(
      1,
      $this->countNotesContaining($order, 'already processing or completed')
    );
  }

  public function test_a_protected_completed_order_reports_paid(): void {
    update_option('blink_protect_order_status', 'yes');
    $order = $this->makeOrder();
    $order->set_status('completed');
    $order->save();

    $this->assertSame('PAID', $this->applier->apply($order, 'PAID', 'webhook'));
  }

  public function test_protection_does_not_apply_to_a_pending_order(): void {
    update_option('blink_protect_order_status', 'yes');
    $order = $this->makeOrder();

    $this->applier->apply($order, 'PAID', 'webhook');

    $this->assertSame('processing', $this->reload($order)->get_status());
  }

  /**
   * The polling path needs to know the order is finished so the customer is
   * redirected; the webhook keeps its original, more cautious answer.
   */
  public function test_a_polling_caller_learns_a_protected_order_is_done(): void {
    update_option('blink_protect_order_status', 'yes');
    $order = $this->makeOrder();
    $order->set_status('processing');
    $order->save();

    $this->assertSame('PAID', $this->applier->apply($order, 'PAID', 'ajax-poll', true));
    $this->assertSame('PENDING', $this->applier->apply($order, 'PAID', 'webhook', false));
  }

  // ------------------------------------------------------------------ notes

  /**
   * The poller runs every few seconds. Without deduplication a protected order
   * accumulated an order note on every single check.
   */
  public function test_repeated_polls_add_at_most_one_note(): void {
    update_option('blink_protect_order_status', 'yes');
    $order = $this->makeOrder();
    $order->set_status('processing');
    $order->save();

    for ($i = 0; $i < 12; $i++) {
      $this->applier->apply($order, 'PAID', 'ajax-poll', true);
    }

    $this->assertSame(
      1,
      $this->countNotesContaining($order, 'already processing or completed')
    );
  }

  /** The webhook's note behaviour is deliberately unchanged. */
  public function test_the_webhook_path_still_adds_a_note_every_time(): void {
    update_option('blink_protect_order_status', 'yes');
    $order = $this->makeOrder();
    $order->set_status('processing');
    $order->save();

    $this->applier->apply($order, 'PAID', 'webhook');
    $this->applier->apply($order, 'PAID', 'webhook');

    $this->assertSame(
      2,
      $this->countNotesContaining($order, 'already processing or completed')
    );
  }

  // -------------------------------------------------------- payment_complete

  public function test_payment_complete_runs_when_the_paid_state_is_unmapped(): void {
    update_option('blink_order_states', [
      OrderStates::PAID => OrderStates::IGNORE,
      OrderStates::EXPIRED => OrderStates::IGNORE
    ]);
    $order = $this->makeOrder();

    $this->applier->completePayment($order, 'txn-123');

    $reloaded = $this->reload($order);
    $this->assertSame('txn-123', $reloaded->get_transaction_id());
    $this->assertNotNull($reloaded->get_date_paid());
  }

  /**
   * The regression. On a default install PAID maps to wc-processing, so the
   * old gate never ran and _date_paid, the transaction id and the
   * woocommerce_payment_complete hook were all skipped for every order.
   */
  public function test_payment_complete_runs_under_the_shipped_default_mapping(): void {
    delete_option('blink_order_states');
    $order = $this->makeOrder();
    $fired = [];
    add_action(
      'woocommerce_payment_complete',
      function ($orderId, $transactionId = '') use (&$fired): void {
        $fired[] = [$orderId, $transactionId];
      },
      10,
      2
    );

    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);

    $reloaded = $this->reload($order);
    $this->assertSame('processing', $reloaded->get_status());
    $this->assertSame('txn-123', $reloaded->get_transaction_id());
    $this->assertNotNull($reloaded->get_date_paid());
    $this->assertCount(1, $fired);
    $this->assertSame([$order->get_id(), 'txn-123'], $fired[0]);
  }

  public function test_payment_complete_leaves_an_explicit_merchant_mapping_alone(): void {
    update_option('blink_order_states', [
      OrderStates::PAID => 'on-hold',
      OrderStates::EXPIRED => 'cancelled'
    ]);
    $order = $this->makeOrder();

    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);

    $reloaded = $this->reload($order);
    $this->assertSame(
      'on-hold',
      $reloaded->get_status(),
      'the bookkeeping must not overrule the merchant\'s mapping'
    );
    $this->assertSame('txn-123', $reloaded->get_transaction_id());
    $this->assertNotNull($reloaded->get_date_paid());
  }

  public function test_mapped_payment_complete_hook_fires_only_once(): void {
    update_option('blink_order_states', [
      OrderStates::PAID => 'on-hold',
      OrderStates::EXPIRED => 'cancelled'
    ]);
    $order = $this->makeOrder();
    $fired = [];
    add_action(
      'woocommerce_payment_complete',
      function ($orderId, $transactionId = '') use (&$fired): void {
        $fired[] = [$orderId, $transactionId];
      },
      10,
      2
    );

    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);

    $order = $this->reload($order);
    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);

    $this->assertSame('on-hold', $this->reload($order)->get_status());
    $this->assertSame([[$order->get_id(), 'txn-123']], $fired);
  }

  /**
   * The non-custodial counterpart of a late payment: the invoice was never
   * paid, the order was cancelled, and then the payment really arrived.
   */
  public function test_payment_complete_credits_an_unpaid_cancelled_order(): void {
    $order = $this->makeOrder();
    $order->update_status('cancelled');

    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);

    $reloaded = $this->reload($order);
    $this->assertSame('processing', $reloaded->get_status());
    $this->assertSame('txn-123', $reloaded->get_transaction_id());
    $this->assertNotNull($reloaded->get_date_paid());
    $this->assertSame(
      1,
      $this->countNotesContaining($order, 'arrived after the order was cancelled')
    );
    $this->assertSame(0, $this->countNotesContaining($order, 'already paid'));
  }

  /**
   * @dataProvider closedStatuses
   */
  public function test_payment_complete_does_not_reopen_a_paid_then_closed_order(
    string $closedStatus
  ): void {
    $order = $this->makeOrder();
    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);
    $order = $this->reload($order);
    $order->update_status($closedStatus);
    $fired = 0;
    add_action('woocommerce_payment_complete', function () use (&$fired): void {
      $fired++;
    });

    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);

    $this->assertSame($closedStatus, $this->reload($order)->get_status());
    $this->assertSame(0, $fired);
    $this->assertSame(1, $this->countNotesContaining($order, 'already paid'));
  }

  /**
   * With the paid state unmapped, WooCommerce's own payment_complete() would
   * accept a cancelled order and move it to processing.
   */
  public function test_unmapped_payment_complete_does_not_reopen_a_paid_then_cancelled_order(): void {
    update_option('blink_order_states', [
      OrderStates::PAID => OrderStates::IGNORE,
      OrderStates::EXPIRED => OrderStates::IGNORE
    ]);
    $order = $this->makeOrder();
    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);
    $order = $this->reload($order);
    $this->assertNotNull($order->get_date_paid());
    $order->update_status('cancelled');

    $this->applier->completePayment($order, 'txn-123', null, 'blink', true);

    $this->assertSame('cancelled', $this->reload($order)->get_status());
    $this->assertSame(1, $this->countNotesContaining($order, 'already paid'));
  }

  public function test_payment_complete_declines_a_protected_order(): void {
    update_option('blink_protect_order_status', 'yes');
    $order = $this->makeOrder();
    $order->update_status('completed');

    $this->applier->completePayment($order, 'txn-123');

    $this->assertSame('', $this->reload($order)->get_transaction_id());
  }
}
