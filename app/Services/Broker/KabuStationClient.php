<?php

namespace App\Services\Broker;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * kabuステーション API（三菱UFJ eスマート証券）の本物のクライアント（docs/06 §6）。公式リファレンス v1.5 に合わせる。
 *
 * - POST /token で APIパスワードからトークンを取り、ヘッダー X-API-KEY に付ける。トークンは暗号化してキャッシュに置き、401 なら 1 回だけ取り直す
 * - 現物の寄成注文：SOR（Exchange 9）・寄成 前場（FrontOrderType 13）・特定口座（AccountType 4）・ExpireDay 0・Price 0。
 *   買いは受渡区分 2（お預り金）と預り区分（設定）、売りは受渡区分 0・預り区分「半角スペース 2 つ」（公式の決まり）
 * - API パスワードとトークンは、ログ・例外のメッセージ・画面に出さない
 * - 銘柄コードは、アプリの 5 桁（例 72030）を kabuステーションの 4 桁（7203）に直して送る
 */
final class KabuStationClient implements BrokerClient
{
    private const TOKEN_KEY = 'kabu-station-token';

    public function __construct(
        private readonly Http $http,
        private readonly string $baseUrl,
        private readonly string $apiPassword,
        private readonly array $orderSettings,
        private readonly int $timeoutSeconds = 10,
    ) {}

    /** API パスワードが .env にあるか（なければ「未設定」。問い合わせはしない） */
    public function isConfigured(): bool
    {
        return $this->apiPassword !== '';
    }

    public function isAvailable(): bool
    {
        try {
            $this->token(refresh: true);

            return true;
        } catch (BrokerUnavailable) {
            return false;
        }
    }

    public function sendOrder(string $code, string $side, int $shares): string
    {
        $buy = $side === 'buy';
        $body = [
            'Symbol' => self::symbol($code),
            'Exchange' => $this->orderSettings['exchange'],
            'SecurityType' => 1,
            'Side' => $buy ? '2' : '1',
            'CashMargin' => 1,
            'DelivType' => $buy ? $this->orderSettings['buy_deliv_type'] : 0,
            'FundType' => $buy ? $this->orderSettings['buy_fund_type'] : '  ',
            'AccountType' => $this->orderSettings['account_type'],
            'Qty' => $shares,
            'FrontOrderType' => $this->orderSettings['front_order_type'],
            'Price' => 0,
            'ExpireDay' => $this->orderSettings['expire_day'],
        ];
        $response = $this->request('post', '/sendorder', $body);
        $json = $response->json() ?? [];
        if (! $response->successful() || ($json['Result'] ?? -1) !== 0 || empty($json['OrderId'])) {
            $code = (int) ($json['Result'] ?? $json['Code'] ?? -1);
            throw new BrokerOrderRejected($code, self::rejectMessage($code, (string) ($json['Message'] ?? '')));
        }

        return (string) $json['OrderId'];
    }

    public function order(string $orderId): ?BrokerOrder
    {
        $response = $this->request('get', '/orders', ['product' => 1, 'id' => $orderId, 'details' => 'true']);
        $item = collect($response->json() ?? [])->first(fn ($o) => strcasecmp((string) ($o['ID'] ?? ''), $orderId) === 0);
        if ($item === null) {
            return null;
        }
        $executions = [];
        foreach ($item['Details'] ?? [] as $d) {
            if ((int) ($d['RecType'] ?? 0) === 8) { // 8 約定
                $executions[] = ['price' => (float) $d['Price'], 'qty' => (int) $d['Qty']];
            }
        }

        return new BrokerOrder($orderId, (int) ($item['OrderQty'] ?? 0), (int) ($item['CumQty'] ?? 0), (int) ($item['State'] ?? 0) === 5, $executions);
    }

    public function positions(): array
    {
        $out = [];
        foreach ($this->request('get', '/positions', ['product' => 1, 'addinfo' => 'false'])->json() ?? [] as $p) {
            if ((int) ($p['AccountType'] ?? 0) !== $this->orderSettings['account_type'] || (string) ($p['Side'] ?? '') !== '2') {
                continue;
            }
            $symbol = (string) $p['Symbol'];
            $out[$symbol] = ($out[$symbol] ?? 0) + (int) ($p['LeavesQty'] ?? 0);
        }

        return $out;
    }

    /** /positions の評価金額（Valuation）の合計。特定口座に限らず、現物の買い建て全部 */
    public function holdingsValue(): float
    {
        $sum = 0.0;
        foreach ($this->request('get', '/positions', ['product' => 1, 'addinfo' => 'true'])->json() ?? [] as $p) {
            if ((string) ($p['Side'] ?? '') === '2') {
                $sum += (float) ($p['Valuation'] ?? 0);
            }
        }

        return $sum;
    }

    public function cash(): float
    {
        return (float) ($this->request('get', '/wallet/cash')->json('StockAccountWallet') ?? 0);
    }

    /** アプリの銘柄コード（5 桁）→ kabuステーションの銘柄コード（4 桁） */
    public static function symbol(string $code): string
    {
        return strlen($code) === 5 && str_ends_with($code, '0') ? substr($code, 0, 4) : $code;
    }

    private function request(string $method, string $path, array $data = []): Response
    {
        foreach ([false, true] as $refresh) {
            try {
                $response = $this->http->timeout($this->timeoutSeconds)->withHeaders(['X-API-KEY' => $this->token($refresh)])
                    ->{$method}($this->baseUrl.$path, $data);
            } catch (ConnectionException) {
                throw new BrokerUnavailable('kabuステーションにつながりません（起動していないか、窓口の設定が違います）');
            }
            if ($response->status() !== 401) {
                return $response;
            }
        }
        throw new BrokerUnavailable('kabuステーションの認証に失敗しました（ログインしているか確かめてください）');
    }

    private function token(bool $refresh = false): string
    {
        if (! $refresh && ($cached = Cache::get(self::TOKEN_KEY))) {
            return Crypt::decryptString($cached);
        }
        if ($this->apiPassword === '') {
            throw new BrokerUnavailable('API パスワードが設定されていません（.env の KABU_API_PASSWORD）');
        }
        try {
            $response = $this->http->timeout($this->timeoutSeconds)->post($this->baseUrl.'/token', ['APIPassword' => $this->apiPassword]);
        } catch (ConnectionException) {
            throw new BrokerUnavailable('kabuステーションにつながりません（起動していないか、窓口の設定が違います）');
        }
        $token = $response->json('Token');
        if (! $response->successful() || ($response->json('ResultCode') ?? -1) !== 0 || ! $token) {
            throw new BrokerUnavailable('kabuステーションのトークンを取れません（ログインしていないか、API パスワードが違います）');
        }
        // 毎朝の強制ログアウトで無効になるので、長くは持たない
        Cache::put(self::TOKEN_KEY, Crypt::encryptString($token), now()->addHours(12));

        return $token;
    }

    private static function rejectMessage(int $code, string $message): string
    {
        $known = [
            21 => '余力不足（可能額不正エラー）',
            11 => '銘柄情報不正エラー（売買停止など）',
            15 => '取引数量単位エラー',
            16 => '取引数量不正エラー',
            100001 => '受渡方法不正エラー',
            100031 => '預り区分エラー',
            100378 => '現物買・売注文抑止エラー',
        ];

        return ($known[$code] ?? '注文が受け付けられませんでした')."（コード {$code}".($message !== '' ? "：{$message}" : '').'）';
    }
}
