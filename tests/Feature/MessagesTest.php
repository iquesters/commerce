<?php

namespace Iquesters\Commerce\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Tests\TestCase;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Organisation\Models\Organisation;

/** The hook of an order an admin cancelled, and the message its buyer gets. */
class MessagesTest extends TestCase
{
    private Organisation $club;

    /** @var list<array{0: string, 1: mixed, 2: array}> hook, subject, data */
    private array $fired = [];

    /** @var list<array{0: string, 1: array, 2: array}> message, person, values */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->actingAs($this->memberOf($this->club, 'admin'));
    }

    /** From now on someone hears the hooks, as iquesters/notifications does. */
    private function listen(): void
    {
        Hook::listen('*', function ($subject, array $data, string $hook) {
            $this->fired[] = [$hook, $subject, $data];
            foreach (Messages::on($hook) as $key => $message) {
                if ($message['when'] && ! $message['when']($subject, $data)) {
                    continue;
                }
                $to = $message['to']($subject, $data);
                foreach (array_is_list($to) ? $to : [$to] as $person) {
                    $this->messages[] = [$key, $person, $message['values']($subject, $data, $person)];
                }
            }
        });
    }

    private function order(array $buyer, array $options = []): Order
    {
        return app(OrderService::class)->create($this->club, $buyer, [['product' => $this->makeProduct($this->club, ['price' => 1200])]], $options);
    }

    private function cancel(Order $order): void
    {
        $this->postJson("/orders/{$order->uid}/cancel", ['reason' => 'Duplicate'])->assertOk();
    }

    public function test_the_buyer_hears_that_an_admin_cancelled_the_order(): void
    {
        // Nobody listens (iquesters/notifications isn't installed): everything works.
        $this->cancel($this->order(['name' => 'Ann Roy']));

        $this->listen();
        $order = $this->order(['name' => 'Rahul Sen', 'email' => 'rahul@example.test', 'phone' => '9800000001']);
        $this->cancel($order);
        $this->assertSame([['commerce.order.cancelled', ['by' => 'admin']]], array_map(fn (array $fired) => [$fired[0], $fired[2]], $this->fired));
        $this->assertSame([$order->id, Order::STATUS_CANCELLED], [$this->fired[0][1]->id, $this->fired[0][1]->status]);
        $about = fn (string $name, Order $order) => ['name' => $name, 'organisation' => 'Alpha Club', 'reference' => $order->reference, 'amount' => '₹1,200.00'];
        $this->assertSame([['commerce.order.cancelled', ['email' => 'rahul@example.test', 'phone' => '9800000001', 'name' => 'Rahul Sen', 'user_id' => null], $about('Rahul Sen', $order)]], $this->messages);

        // Only their account is on the order (e.g. a membership's: it has a ref_type, and no record of its own).
        $this->messages = [];
        $buyer = $this->makeUser();
        $this->cancel($order = $this->order(['user_id' => $buyer->id], ['source' => 'membership', 'ref_type' => 'membership']));
        $this->assertSame([['commerce.order.cancelled', ['email' => $buyer->email, 'phone' => null, 'name' => $buyer->name, 'user_id' => $buyer->id], $about($buyer->name, $order)]], $this->messages);
    }

    public function test_an_order_of_another_modules_record_is_left_to_that_module(): void
    {
        $this->listen();
        $this->cancel($this->order(['name' => 'Rahul Sen', 'email' => 'rahul@example.test'], ['ref_type' => 'event_registration', 'ref_id' => 42]));

        $this->assertSame(['commerce.order.cancelled'], array_column($this->fired, 0));
        $this->assertSame([], $this->messages);
    }

    public function test_other_ways_an_order_ends_say_nothing(): void
    {
        $this->listen();
        $order = $this->order(['name' => 'Rahul Sen', 'email' => 'rahul@example.test']);
        app(OrderService::class)->cancel($order, 'Changed plans');
        $this->postJson("/orders/{$order->uid}/cancel", ['reason' => 'Duplicate'])->assertStatus(422);

        $this->assertSame([], $this->fired);
    }

    public function test_the_message_is_on_by_email(): void
    {
        $message = Messages::get('commerce.order.cancelled');

        $this->assertSame([['email'], ['email'], 'commerce', false], [$message['default'], $message['recommended'], $message['module'], $message['required']]);
        $this->assertSame('Order {{reference}} is cancelled', $message['email']['subject']);
        $this->assertSame(['text' => 'Your order {{reference}} ({{amount}}) is cancelled. If you have a question, please contact {{organisation}}.'], $message['short']);
    }
}
