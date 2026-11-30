# 网吧实名上网 · 会员模型与开机准入

纯 PHP（`>=8.2`，零第三方依赖）实现的实名开机准入域模型。核心原则一句话：

> **凡是拿不准的情况，一律拒绝开机（fail-closed）。**

## 一、事故根因：`__get` 与 `__isset` 必须成对出现

旧会员类的字段都存在内部数组里、只实现了 `__get`。PHP 对重载属性有一个关键行为：

- `isset($obj->prop)`、`empty($obj->prop)`、`$obj->prop ?? $default` **不会调用 `__get`，只调用 `__isset`**；
- 类里没有 `__isset` 时，这些写法对任何重载属性一律返回「不存在」。

于是 `if (isset($member->status)) { ...限制检查... }` 的条件恒为 `false`，
未成年、限制时段、公安封禁等检查被整段跳过——受限人员照常开机。

本仓库的探针脚本可以复现（见下方「验证」），修复方式是 `Member` 同时实现两个魔术方法，
并且 `__isset` 用 `array_key_exists` 而不是 `isset($this->data[$k])`：

| 数据状态 | `__isset` 返回 | 语义 | 准入处理 |
|---|---|---|---|
| 键不存在 | `false` | 数据缺失/故障 | 组装阶段直接拒绝 |
| 键存在，值为 `null` | `true` | **合法为空 / 未知** | 按未知从严处理 |
| 键存在，有值 | `true` | 正常数据 | 正常判断 |

> 注意 PHP 的一个语言事实：`empty(null)` 和 `empty([])` 都为 `true`，
> 所以「未知(null)」与「明确无窗口([])」必须用严格比较 `=== null` / `=== []` 区分，
> 不能用 `empty()`。`isset` 负责的是第三态——「键根本不存在」。

## 二、目录结构

```
src/
  Exception/      DomainException / SourceDataException / PoliceException（稳定 reason code）
  Support/        Clock、SystemClock、FixedClock、Logger、Null/Stderr Logger、自动加载配套
  Identity/       IdCard（GB11643 校验）、TimeWindow、PoliceVerdict、PoliceClient 端口、
                  HttpPoliceClient、PoliceCache、Apcu/Array 缓存、CachedPoliceClient
  Model/          MemberStatus、Member（魔术三态模型）、MemberAssembler（三源组装）
  Admission/      AdmissionDecision、PowerOnGuard（准入总闸门）
tests/            48 个零依赖测试，含事故回归用例
demo/             端到端演示、性能基准、生产装配示例
```

## 三、三个数据源如何合并

字段来自 **数据库、身份证读卡器、公安接口** 三处，由 `MemberAssembler` 两阶段合并：

1. `prepareLocal()`（零 IO）：必填字段存在性 → 空白串拒绝 → 身份证国标校验
   → 人证一致（证件号/姓名/性别三方交叉比对）→ 刷卡时效（5 分钟内、禁止未来时间戳）。
2. `withPolice()`（一次网络，带缓存）：取公安裁决，补齐 `policeStatus` 与限制时段窗口。

任何一步不确定都抛领域异常，**不会产出一个"半残"的 Member**。
模型经严格工厂 `Member::build()` 构造，schema 外字段、非法 null、坏类型全部拒绝。

### 合法为空怎么处理

- `policeStatus = null`：仅当公安字段尚未取得；准入流程里接口调不通时根本不会走到这，
  而是在守卫层直接拒绝，不存在"null 当正常放行"的分支。
- `restrictedWindows = null`（未知）与 `[]`（接口明确告知当前无窗口）语义不同：
  对 `watch` 重点关注人员，窗口未知 → **拒绝**；明确空窗口 → 该维度放行。

## 四、准入检查顺序（先本地零成本、后外部接口，失败短路）

1. 本地组装校验失败 → 拒绝（脏数据不浪费一次公安调用）
2. 账号停用/注销 → 拒绝（本地短路，不打公安接口）
3. 公安接口超时/5xx/报文非法 → **拒绝（`police_unavailable`，绝不放行）**
4. 公安裁决 `blocked` → 拒绝
5. 实名身份证周岁 `< 18` → 拒绝（生日当天满岁，纯整数计算）
6. 当前时间命中限制时段窗口，或 `watch` 人员窗口未知 → 拒绝
7. 全部通过 → 允许

顶层还有 `Throwable` 兜底：任何未预期异常（含 PHP `Error`）也只会变成拒绝决策。

## 五、上千门店高峰不能变慢

- **热路径零魔术**：`PowerOnGuard` 全部走显式访问器（方法调用 + 数组取键）。
  实测魔术 `__get` 约为访问器的 **2.9 倍** 开销，魔术方法只保留给框架层通用属性访问。
- **公安结果缓存**：`CachedPoliceClient` + APCu（fpm 多进程共享），
  缓存键为 `sha256(身份证号)` 不落明文，TTL 60s；同人员换机、重登直接命中本机内存。
  缓存只存成功裁决，异常绝不缓存成否定结论；缓存自身故障只降级直连。
- **快速失败**：公安 HTTP 连接 1s / 总超时 2s，接口抖动时快速拒绝而不是挂死前台。
- **无反射、无注解、无 ORM hydration、无 DateTime 分配**；年龄与窗口都是整数比较。

实测（PHP 8.5 CLI + OPcache）：完整准入（缓存命中）**单次约 4µs、单进程约 24 万次/秒**，
身份证国标解析单次约 0.4µs。

## 六、验证

```bash
php tests/run.php                              # 48 项测试
php demo/power_on_demo.php                     # 端到端场景演示（含 stderr 审计日志）
php -d opcache.enable_cli=1 demo/benchmark.php # 性能基准
php -r 'require "demo/production_wiring.php";' # 生产装配冒烟
```

关键回归用例：`tests/MemberModelTest.php` 验证 `__isset` 三态，
`tests/PowerOnGuardTest.php` 中「事故回归」用旧系统同构的 `isset` 写法证明 blocked 必被挡。

## 七、接入约定

- 数据库行与读卡器报文以关联数组传入 `PowerOnGuard::check($dbRow, $readerPayload)`，
  返回 `AdmissionDecision`（`allowed` / 稳定 `reason` / 中文 `message` / 审计 `context`）。
- reason code 全部是英文常量（见 `PowerOnGuard` 与两个异常类），网关按码统计告警，
  中文文案只用于展示与日志。
- 日志/审计 context 不含身份证号、姓名等 PII；需要排查时按 `memberId` 关联。
- 传输层通过 callable 注入 `HttpPoliceClient`，单测不打真实网络；
  生产用默认 cURL 传输，门店证书与鉴权头可在自定义 transport 中加入。
