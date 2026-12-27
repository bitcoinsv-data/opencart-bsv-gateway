<?php

declare(strict_types=1);

/**
 * The storefront controller: the button on the checkout page, the payment page and its status calls, on the shop of
 * shop.php with the parts of OpenCart that the controller uses.
 */

namespace Opencart\System\Engine {
    if (!class_exists(Controller::class)) {
        class Controller
        {
            public function __construct(protected Registry $registry)
            {
            }

            public function __get(string $key): mixed
            {
                return $this->registry->get($key);
            }
        }
        class Model extends Controller
        {
        }
    }
}

namespace {
    use BsvData\Gateway\Engine;
    use BsvData\Gateway\OpenCart\OpenCartPlatform;

    require_once __DIR__ . '/shop.php';
    require_once __DIR__ . '/../catalog/model/payment/bitcoinsv.php';
    require_once __DIR__ . '/../catalog/controller/payment/bitcoinsv.php';

    /** The payment page and the checkout of one shop, visited by one customer. */
    class Visit
    {
        public object $session;
        /** @var array<string, mixed> what the payment page was made with */
        public array $page = [];
        /** @var array<string, string> */
        private array $texts;
        private \Opencart\System\Engine\Registry $registry;

        public function __construct(private Shop $shop, string $name = 'Test shop')
        {
            $_ = [];
            require __DIR__ . '/../catalog/language/en-gb/payment/bitcoinsv.php';
            $this->texts = $_;
            $this->session = (object) ['data' => []];
            $this->registry = (new ReflectionProperty(Shop::class, 'registry'))->getValue($shop);
            $shop->config->values = ['payment_bitcoinsv_status' => 1, 'config_language' => 'en-gb', 'config_name' => $name] + $shop->config->values;
            $texts = $this->texts;
            foreach ([
                'session' => $this->session,
                'language' => new class ($texts) {
                    public function __construct(private array $texts)
                    {
                    }

                    public function get(string $key): string
                    {
                        return $this->texts[$key] ?? $key;
                    }
                },
                'load' => new class ($this) {
                    public function __construct(private Visit $visit)
                    {
                    }

                    public function language(string $route): void
                    {
                    }

                    public function model(string $route): void
                    {
                    }

                    public function controller(string $route): string
                    {
                        return '';
                    }

                    public function view(string $route, array $data): string
                    {
                        $this->visit->page = $data;

                        return '';
                    }
                },
                'url' => new class () {
                    public function link(string $route, string $args = ''): string
                    {
                        return $route . ($args === '' ? '' : '&' . $args);
                    }
                },
                'document' => new class () {
                    public function setTitle(string $title): void
                    {
                    }
                },
                'model_extension_bitcoinsv_payment_bitcoinsv' => new class ($this->registry, $shop) extends \Opencart\Catalog\Model\Extension\Bitcoinsv\Payment\Bitcoinsv {
                    public function __construct(\Opencart\System\Engine\Registry $registry, private Shop $shop)
                    {
                        parent::__construct($registry);
                    }

                    public function engine(): ?Engine
                    {
                        return $this->shop->restart();
                    }

                    public function buildEngine(): Engine
                    {
                        return $this->shop->restart();
                    }

                    public function platform(): OpenCartPlatform
                    {
                        return new OpenCartPlatform($this->registry);
                    }

                    public function getToken(int $order_id): string
                    {
                        return 'key' . $order_id;
                    }

                    public function addToken(int $order_id): string
                    {
                        return 'key' . $order_id;
                    }

                    public function acquireOrderLock(int $order_id): bool
                    {
                        return true;
                    }

                    public function releaseOrderLock(int $order_id): void
                    {
                    }
                },
            ] as $key => $object) {
                $this->registry->set($key, $object);
            }
        }

        private function call(string $method, array $get = []): string
        {
            $response = new class () {
                public string $output = '';

                public function addHeader(string $header): void
                {
                }

                public function setOutput(string $output): void
                {
                    $this->output = $output;
                }

                public function redirect(string $url): void
                {
                    $this->output = $url;
                }
            };
            $this->registry->set('response', $response);
            $this->registry->set('request', (object) ['get' => $get, 'server' => ['REQUEST_METHOD' => 'POST']]);
            (new \Opencart\Catalog\Controller\Extension\Bitcoinsv\Payment\Bitcoinsv($this->registry))->$method();

            return $response->output;
        }

        /** The last step of the checkout, as OpenCart does it for goods to ship: an order with a status is not changed. */
        public function checkout(int $newOrder, string $method = 'bitcoinsv.bitcoinsv'): int
        {
            $this->session->data['payment_method'] = ['name' => 'Bitcoin SV (BSV)', 'code' => $method];
            if (empty($this->session->data['order_id'])) {
                $this->shop->order($newOrder, 10.0, 'USD', $method);
                $this->shop->db->query('UPDATE `' . DB_PREFIX . "order` SET `order_status_id` = '0' WHERE `order_id` = '{$newOrder}'");
                $this->session->data['order_id'] = $newOrder;
            }

            return $this->session->data['order_id'];
        }

        public function confirm(): array
        {
            return json_decode($this->call('confirm'), true);
        }

        /** The payment page: its state, texts and the link of its button. */
        public function pay(int $order): array
        {
            $this->call('pay', ['order_id' => (string) $order, 'key' => 'key' . $order]);

            return ['msg' => $this->page['view']['msg'], 'text' => $this->page['status_text'] . ' ' . $this->page['detail_text'], 'next' => $this->page['view']['next']];
        }
    }

    // From the checkout to the paid order
    $s = new Shop();
    $v = new Visit($s, 'Tom &amp; Jerry&#039;s &quot;Toys&quot;');
    $v->checkout(1);
    $json = $v->confirm();
    assertTrue(str_starts_with($json['redirect'] ?? '', 'extension/bitcoinsv/payment/bitcoinsv.pay') && $s->status(1) === 'Pending', 'The customer confirms the order and goes to the payment page');
    $page = $v->pay(1);
    assertTrue($page['msg'] === 'waiting' && $page['next'] === '', 'The page asks for the payment and has no other button');
    assertEquals('Return to Tom & Jerry\'s "Toys"', $v->page['labels']['continue'], 'The name of the shop is written as the merchant typed it');
    $again = $v->confirm();
    assertEquals($json, $again, 'A second click on Pay leads to the same payment page');
    $tx = $s->pay($s->row(1)['address'], Q_SATS);
    $s->poll(1);
    $page = $v->pay(1);
    assertTrue($page['msg'] === 'seen' && str_starts_with($page['next'], 'checkout/success'), 'The payment is there: the button leads to the success page of the shop, which empties the cart');
    $s->confirm($tx);
    $s->poll(1);
    $page = $v->pay(1);
    assertTrue($page['msg'] === 'paid' && str_starts_with($page['next'], 'checkout/success'), 'The order is paid: the button leads to the success page of the shop');
    assertTrue(isset($v->confirm()['error']), 'A paid order cannot be paid again');

    // The order is not paid: the button does not lead to "Your order has been placed!"
    foreach (['short' => 40_000_000, 'late' => Q_SATS, 'unconfirmed' => Q_SATS] as $kind => $sats) {
        $s = new Shop();
        $v = new Visit($s);
        $v->checkout(1);
        $v->confirm();
        $v->pay(1);
        if ($kind === 'late') {
            $s->cron(1000);
        }
        $s->pay($s->row(1)['address'], $sats);
        $s->cron();
        $s->cron($kind === 'unconfirmed' ? 86400 + 1000 : 1000);
        $page = $v->pay(1);
        assertTrue($page['msg'] === 'closed_' . $kind && str_starts_with($page['next'], 'common/home'), "The order ended as {$kind}: the button leads to the home page");
        $json = $v->confirm();
        assertTrue(($v->session->data['order_id'] ?? 0) === 1, "The order ended as {$kind}: the checkout does not ask for the money again");
    }

    // The payment of an order was dropped after the invoice expired: the page says so, and the checkout makes a new order
    foreach (['short' => [40_000_000, []], 'late' => [Q_SATS, []], 'late, with a status of its own' => [Q_SATS, ['payment_bitcoinsv_expired_paidlate_status_id' => 10]]] as $kind => [$sats, $statuses]) {
        $s = new Shop([], $statuses);
        $v = new Visit($s);
        $v->checkout(1);
        $v->confirm();
        $v->pay(1);
        if ($kind !== 'short') {
            $s->cron(1000);
        }
        $tx = $s->pay($s->row(1)['address'], $sats);
        $s->cron();
        $s->cron(1000);
        $s->chain->txs[$tx]['dropped'] = true;
        $s->cron(HOUR + 10);
        $s->cron(HOUR + 10);
        $page = $v->pay(1);
        assertTrue($page['msg'] === 'invoice_expired' && str_starts_with($page['next'], 'checkout/checkout'), "Dropped after the order ended as {$kind}: the button leads to the checkout");
        $v->checkout(2);
        assertTrue(str_starts_with($v->confirm()['redirect'] ?? '', 'checkout/checkout') && !isset($v->session->data['order_id']), "Dropped after the order ended as {$kind}: the checkout starts again");
        $v->checkout(2);
        $json = $v->confirm();
        assertTrue(str_contains($json['redirect'] ?? '', 'order_id=2') && $v->pay(2)['msg'] === 'waiting', "Dropped after the order ended as {$kind}: the new order can be paid");
    }

    // The customer went to another payment service first, which gave the order a status, and comes back for BSV
    foreach ([1 => true, 10 => true, 2 => false] as $status => $new) {
        $s = new Shop();
        $v = new Visit($s);
        $v->checkout(1, 'other.other');
        $s->setStatus(1, $status);
        $v->checkout(2);
        $json = $v->confirm();
        if (!$new) {
            assertTrue(isset($json['error']) && ($v->session->data['order_id'] ?? 0) === 1, 'The order was paid with the other method: it cannot be paid again');
            continue;
        }
        assertTrue(str_starts_with($json['redirect'] ?? '', 'checkout/checkout') && !isset($v->session->data['order_id']), 'Another payment method opened the order, status ' . $s->status(1) . ': the checkout starts again');
        $v->checkout(2);
        assertTrue(str_contains($v->confirm()['redirect'] ?? '', 'order_id=2') && $v->pay(2)['msg'] === 'waiting', 'and the new order can be paid');
    }

    // The merchant canceled the order
    $s = new Shop();
    $v = new Visit($s);
    $v->checkout(1);
    $v->confirm();
    $v->pay(1);
    $s->setStatus(1, 7);
    assertTrue(isset($v->confirm()['error']) && str_starts_with($v->pay(1)['next'], 'common/home'), 'A canceled order cannot be paid');
}
