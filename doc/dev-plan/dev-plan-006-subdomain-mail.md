# dev-plan-006 サブドメインのサービスのメール（SES と Google Workspace）

作成日 2026-11-29  
状態 計画（未着手）  
対象 `xxx.hannari.dev` に VPS や AWS で構築するサービス（`xxx` はサービス名）  
関連 `dev-plan-005-contact-form.md`

> SES と Google の条件・上限は、公式の最新情報で未確認です。構築の前に確認します。

## 目的

サービスごとのメールを、業務メール（`@hannari.dev`）に影響を与えずに送受信できるようにする。

## 方針

| 用途 | アドレス（例・仮） | 担当 |
| --- | --- | --- |
| システムの送信元 | `noreply@xxx.hannari.dev` | Amazon SES |
| 問い合わせの受付と返信 | `support-xxx@hannari.dev` | Google Workspace |
| システムメールの `Reply-To` | `support-xxx@hannari.dev` | 返信が受付に届く |

送信元をサブドメインにする理由:

- サービスごとに DKIM と送信の評価が分かれ、不達や苦情が業務メールに影響しにくい。
- `hannari.dev` の SPF（Google と、フォームを送るさくら）を変更しない。
- 送信権限をサブドメインに絞れば、認証情報が漏れても業務アドレスを名乗れない。

## 受信の設定（Google Workspace）

1. 管理コンソールで、`support-xxx` をユーザーのメール エイリアスに追加する。複数人で対応する場合はグループにして、外部からの投稿を許可する。
2. Gmail の「他のメールアドレスを追加」で、`support-xxx` から返信できるようにする（手順は dev-plan-005 の 1-2）。
3. Gmail のフィルターで、サービスごとにラベルを付ける。

`hannari.dev` の MX をそのまま使うため、DNS の変更は不要。エイリアスには 1 ユーザーあたりの上限（30 個）があるので、サービスが増えたらグループを使う。

## 送信の設定（SES と Cloudflare）

リージョンは東京（`ap-northeast-1`）の例。

1. SES で ID `xxx.hannari.dev` を作成し、Easy DKIM を有効にする。
2. カスタム MAIL FROM に `bounce.xxx.hannari.dev` を指定する。
3. Cloudflare の DNS に次を追加する。値は SES の画面に表示されるものを使う。

| タイプ | 名前 | 内容 |
| --- | --- | --- |
| CNAME（3 件） | `<トークン>._domainkey.xxx` | `<トークン>.dkim.amazonses.com`（DNS only） |
| MX | `bounce.xxx` | `feedback-smtp.ap-northeast-1.amazonses.com`（優先度 10） |
| TXT | `bounce.xxx` | `v=spf1 include:amazonses.com ~all` |

4. 本番アクセスを申請する。サンドボックスのままでは、確認済みの宛先にしか送れない。
5. アプリの送り方を決める。

| 実行場所 | 送り方 |
| --- | --- |
| AWS（EC2、ECS、Lambda など） | IAM ロールで SES API を呼ぶ。認証情報を保存しない |
| VPS | SES の SMTP 認証情報で `email-smtp.ap-northeast-1.amazonaws.com:587`（STARTTLS）。秘密情報として管理し、Git にコミットしない |

IAM の権限は、送信操作と、送信元 `xxx.hannari.dev` に限定する。

### DMARC

`_dmarc.hannari.dev` の方針（`p=none`）はサブドメインにも適用される。DKIM と MAIL FROM を上のように設定すれば `PASS` になる想定。

## 運用

- SES の抑制リストを有効にし、バウンスと苦情の通知（SNS など）を受け取る。割合が高いと送信が停止されることがある。
- 抑制リストや送信制限には AWS アカウント単位の部分がある。重要なサービスはアカウントやリージョンの分離を検討する。
- 宣伝を含むメールは、配信停止の手段を付け、通知用とは別の送信元（サブドメイン）にする。

## 採用しない構成

| 構成 | 理由 |
| --- | --- |
| `support-xxx@hannari.dev` を SES の送信元にする | `hannari.dev` 全体を SES で認証することになり、分離の利点が薄れる |
| `support@xxx.hannari.dev` で受信する | サブドメインの MX と Google 側の追加設定が必要 |

## サービス追加時のチェックリスト

- [ ] サービス名（`xxx`）を決める
- [ ] `support-xxx` のエイリアス（またはグループ）と差出人を追加し、送受信を確認する
- [ ] SES の ID、DKIM、MAIL FROM を設定し、DNS を追加する
- [ ] 本番アクセスを確認する（アカウントとリージョンごと）
- [ ] 送信権限を限定した IAM ロールまたは SMTP 認証情報を用意する
- [ ] テスト送信で SPF、DKIM、DMARC がすべて `PASS` になる
- [ ] `Reply-To` への返信が `support-xxx` に届く
- [ ] バウンスと苦情の通知を受け取れる
- [ ] サービスのプライバシーポリシーに、利用する事業者を記載する

## 事前に確認すること

- SES の本番アクセスの条件、送信上限、料金
- Google Workspace のエイリアスとグループの上限
- VPS の事業者に、送信ポート（587）の制限がないか
