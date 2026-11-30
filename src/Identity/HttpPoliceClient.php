<?php

declare(strict_types=1);

namespace Icafe\Identity;

use Icafe\Exception\PoliceException;
use Icafe\Exception\SourceDataException;
use Icafe\Support\Clock;

/**
 * 公安接口 HTTP 客户端。
 *
 * 传输层通过 callable 注入，默认走 cURL；单测可注入假传输，不打真实网络。
 * 超时必须短（建议连接 1s / 总超时 2s）：上千门店高峰期接口抖动时，
 * 宁可快速失败走"拒绝开机"，也不能把开机请求挂在长连接上拖垮门店前台。
 *
 * transport 契约：
 *   function(string $url, string $jsonBody, array $headers): array{status:int, body:string}
 *   传输层自身故障直接抛异常，由本类统一包装成 PoliceException。
 */
final class HttpPoliceClient implements PoliceClient
{
    /** @var callable */
    private $transport;

    /**
     * @param array{connectTimeout:float, timeout:float} $options
     */
    public function __construct(
        private readonly string $endpoint,
        private readonly Clock $clock,
        ?callable $transport = null,
        private readonly array $options = ['connectTimeout' => 1.0, 'timeout' => 2.0],
    ) {
        $this->transport = $transport ?? self::defaultTransport();
    }

    public function lookup(string $idCardNumber): PoliceVerdict
    {
        $payload = json_encode(['idCard' => $idCardNumber], JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            throw new PoliceException(PoliceException::TRANSPORT_ERROR, '公安请求编码失败');
        }

        try {
            $response = ($this->transport)(
                $this->endpoint,
                $payload,
                ['Content-Type: application/json'],
                $this->options,
            );
        } catch (PoliceException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PoliceException(
                PoliceException::TRANSPORT_ERROR,
                '公安接口传输失败：' . $e->getMessage(),
                $e,
            );
        }

        if (!is_array($response) || !isset($response['status'], $response['body'])
            || !is_int($response['status']) || !is_string($response['body'])
        ) {
            throw new PoliceException(PoliceException::BAD_RESPONSE, '公安接口响应结构非法');
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new PoliceException(
                PoliceException::BAD_STATUS,
                "公安接口 HTTP {$response['status']}",
            );
        }

        try {
            $decoded = json_decode($response['body'], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new PoliceException(PoliceException::BAD_RESPONSE, '公安接口响应不是合法 JSON', $e);
        }

        return $this->hydrate($decoded);
    }

    /**
     * 把接口报文严格水化：缺字段、错类型一律异常（fail-closed），
     * 不信任对端任何字段的存在性。
     */
    private function hydrate(mixed $decoded): PoliceVerdict
    {
        if (!is_array($decoded) || !isset($decoded['status']) || !is_string($decoded['status'])) {
            throw new PoliceException(PoliceException::BAD_RESPONSE, '公安接口缺少 status 字段');
        }

        $windows = [];
        if (array_key_exists('restrictedWindows', $decoded)) {
            if (!is_array($decoded['restrictedWindows'])) {
                throw new PoliceException(
                    PoliceException::BAD_RESPONSE,
                    '公安接口 restrictedWindows 字段类型非法',
                );
            }
            try {
                foreach ($decoded['restrictedWindows'] as $w) {
                    if (!is_array($w) || !isset($w['start'], $w['end'])
                        || !is_string($w['start']) || !is_string($w['end'])
                    ) {
                        throw new PoliceException(
                            PoliceException::BAD_RESPONSE,
                            '公安接口限制时段条目结构非法',
                        );
                    }
                    $weekdays = isset($w['weekdays']) && is_array($w['weekdays'])
                        ? array_values($w['weekdays'])
                        : [0, 1, 2, 3, 4, 5, 6];
                    $windows[] = TimeWindow::fromStrings($w['start'], $w['end'], $weekdays);
                }
            } catch (SourceDataException $e) {
                // 时段配置非法同样属于"对端数据不可信"，按接口故障处理
                throw new PoliceException(PoliceException::BAD_RESPONSE, $e->getMessage(), $e);
            }
        }

        try {
            return PoliceVerdict::create($decoded['status'], $windows, $this->clock->now());
        } catch (SourceDataException $e) {
            throw new PoliceException(PoliceException::BAD_RESPONSE, $e->getMessage(), $e);
        }
    }

    /**
     * 默认 cURL 传输：强制短超时、HTTP/1.1 保持连接池友好。
     *
     * @return callable
     */
    public static function defaultTransport(): callable
    {
        if (!extension_loaded('curl')) {
            throw new \LogicException('cURL 扩展未加载，且未注入自定义 transport');
        }

        return static function (string $url, string $body, array $headers, array $options): array {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => (int) ($options['connectTimeout'] * 1000),
                CURLOPT_TIMEOUT_MS => (int) ($options['timeout'] * 1000),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            ]);

            $raw = curl_exec($ch);
            if ($raw === false) {
                $err = curl_error($ch);
                curl_close($ch);
                throw new PoliceException(PoliceException::TRANSPORT_ERROR, "cURL 错误：{$err}");
            }

            $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            return ['status' => $status, 'body' => $raw];
        };
    }
}
