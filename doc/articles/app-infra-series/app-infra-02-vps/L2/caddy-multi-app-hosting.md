---
title: CaddyでVPS 1台に複数アプリを載せる（証明書の更新作業をなくす構成）
description: Caddyを共通の入口にして、証明書の取得と更新を自動化し、サブドメインごとにアプリを追加しやすくする構成を解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

| レベル | 記事 |
| --- | --- |
| L1 | [NginxとDockerでアプリを1つ公開する](/journal/vps-docker-web-app-infra/) |
| **L2（この記事）** | Caddyで複数のアプリを載せる |
| L3 | [Traefikでアプリ基盤を作る](/journal/traefik-docker-platform/) |
| L4 | [Kubernetes（k3s）で運用する](/journal/kubernetes-k3s-platform/) |

L1では、VPS 1台でアプリを1つ公開しました。この構成のまま2つ目のアプリを載せようとすると、次の問題にぶつかります。

| 困りごと | 原因 |
| --- | --- |
| 2つ目のアプリを公開できない | アプリのNginxが80番・443番を直接使っている |
| 証明書の作業が増える | ドメインごとに、取得・コピー・更新hook・reloadが必要になる |
| 他のアプリと衝突する | `container_name: nginx` のように名前が固定されている |

そこで、アプリの手前に **Caddy** を共通の入口（Edge）として置きます。

> この記事のドメイン名とIPアドレスは説明用の値です。設定例は要点が分かるように簡略化しています。本番に適用する前に、必ず検証環境で確認してください。

## Caddyを選ぶ理由

Caddyは、HTTPSを標準で自動化するWebサーバーです。設定ファイル（Caddyfile）にドメイン名を書くだけで、次の処理を行います。

- Let's Encryptなどから証明書を取得する
- 期限が近づくと自動で更新し、止めずに反映する
- HTTPへのアクセスをHTTPSへ転送する

| 作業 | Nginx + certbot | Caddy |
| --- | --- | --- |
| 証明書の取得 | コマンドを実行 | 自動 |
| 更新と反映 | タイマー、deploy hook、reload | 自動 |
| ACME確認用の `location` | 自分で書く | 不要 |
| HTTPS転送の設定 | 自分で書く | 自動 |
| snap版Docker向けの証明書コピー | 必要 | 不要（Dockerボリュームに保存） |

なくなるのは更新の **作業** であって、**監視** は引き続き必要です。DNSの変更やポートの閉鎖があると、自動更新も失敗します。

## 全体像

```text
        catalog / analytics / report .example.com → 同じVPSのIPアドレス
                              │ 80 / 443 のみ公開
                              ▼
              ┌──── Caddy（共通の入口）────┐
              │ 証明書・HTTPS・認証・振り分け │
              └─┬────────────┬────────────┬─┘
   catalog_ingress   analytics_ingress   report_ingress
                ▼            ▼            ▼
           Catalog Web   Analytics     Report
                │
           Catalog PHP → 外部のSQL Server
```

`analytics` と `report` は、後から追加するアプリの例です。設計のルールは4つです。

1. 80番・443番を公開するのはCaddyだけ。アプリは `ports:` を持たない
2. 1アプリ = 1ディレクトリ = 1つのComposeプロジェクト
3. 入口ネットワークはアプリごとに分け、アプリ同士は通信できないようにする
4. 名前は揃える（ディレクトリ名・プロジェクト名・サブドメイン名）

## ディレクトリ構成

```text
/home/appuser/
  edge/
    docker-compose.yml
    caddy/
      Caddyfile          # 共通設定
      sites/
        catalog.caddy    # 1アプリ = 1ファイル
        analytics.caddy
    logs/
  apps/
    catalog/             # docker-compose.yml、ソース、.env
    analytics/
```

秘密情報（`.env` など）はアプリごとに管理し、共有しません。

## 手順1：ネットワークを作る

複数のComposeプロジェクトで共有するネットワークは、先に作っておきます。サブネットを固定すると、後でアクセス元を限定するときに使えます。

```bash
docker network create --subnet 172.30.10.0/24 catalog_ingress
```

## 手順2：Caddyを起動する

`edge/docker-compose.yml`：

```yaml
name: edge

services:
  caddy:
    image: caddy:2-alpine        # 本番では確認したバージョンに固定する
    ports:
      - "80:80"
      - "443:443"
      - "443:443/udp"            # HTTP/3を使う場合
    volumes:
      - ./caddy:/etc/caddy:ro
      - ./logs:/var/log/caddy
      - caddy_data:/data         # 証明書と秘密鍵の保存先
      - caddy_config:/config
    networks:
      - catalog_ingress
    restart: unless-stopped

volumes:
  caddy_data:
  caddy_config:

networks:
  catalog_ingress:
    external: true
```

`caddy_data` ボリュームは **消さないでください**。消すと証明書を取り直すことになり、繰り返すと認証局の発行回数制限にかかります。`docker compose down -v` は使わず、バックアップの対象にします。

## 手順3：Caddyfileを書く

`edge/caddy/Caddyfile`：

```caddyfile
{
	email admin@example.com
	# 試験中はステージング環境を使う（本番に切り替えるときに削除する）
	acme_ca https://acme-staging-v02.api.letsencrypt.org/directory
}

# 全アプリ共通の設定
(common) {
	encode zstd gzip
	header {
		X-Content-Type-Options nosniff
		X-Frame-Options SAMEORIGIN
	}
	log {
		output file /var/log/caddy/{args[0]}.log {
			roll_size 20MiB
			roll_keep 5
		}
	}
}

# 標準的なアプリ用のひな形（引数：ドメイン名、転送先）
(app) {
	{args[0]} {
		import common {args[0]}
		reverse_proxy {args[1]}
	}
}

# 登録していないホスト名へのHTTPアクセスは切断する
http:// {
	abort
}

import sites/*.caddy
```

アプリが自前のログイン画面を持っている場合、サイト定義は **1行** で済みます。

```caddyfile
# sites/analytics.caddy
import app analytics.example.com analytics-web:8080
```

アクセス制限が必要なアプリは、そのファイルに直接書きます。次の例は「許可IPはそのまま、それ以外はBasic認証」です。

```caddyfile
# sites/catalog.caddy
catalog.example.com {
	import common catalog.example.com

	@outside not remote_ip 198.51.100.20
	basic_auth @outside {
		staff <caddy hash-password で作ったハッシュ>
	}

	request_body {
		max_size 10MB
	}

	reverse_proxy catalog-web:80
}
```

パスワードのハッシュは次のコマンドで作ります。

```bash
# Caddyを起動する前でも実行できる
docker run --rm -it caddy:2-alpine caddy hash-password
```

表示された値を、`<caddy hash-password で作ったハッシュ>` と置き換えます。

Nginxで使っていた `.htpasswd` のハッシュは、形式（`$apr1$` など）によってはそのまま使えません。作り直してください。

`reverse_proxy` は `Host` を引き継ぎ、`X-Forwarded-For` / `X-Forwarded-Proto` / `X-Forwarded-Host` を自動で付けます。クライアントが勝手に付けた値は、標準では信用しません。

## 手順4：アプリ側を直す

アプリはHTTPSを担当しなくなります。まず、L1の構成を新しい場所にコピーします。元のディレクトリは、戻すときのために変更せず残します。

```bash
mkdir -p /home/appuser/apps
sudo cp -a /home/appuser/system /home/appuser/apps/catalog   # 所有者と権限を保つ
```

コピー先の `apps/catalog/docker-compose.yml` は次の形にします。

```yaml
name: catalog

services:
  web:
    build:
      context: .
      dockerfile: ./docker/nginx/Dockerfile
    volumes:
      - ./src/:/var/www/html
      - ./docker/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro
    networks:
      ingress:
        aliases: [catalog-web]
      internal:
    restart: unless-stopped

  backend:
    build:
      context: .
      dockerfile: ./docker/php/Dockerfile
      target: prod
    volumes:
      - ./src/backend/:/var/www/html/backend
    user: www-data
    networks: [internal]
    restart: unless-stopped

networks:
  ingress:
    external: true
    name: catalog_ingress
  internal:
```

変更点は次のとおりです。

| 対象 | 変更 |
| --- | --- |
| Compose | `ports:` と `container_name` を削除し、入口ネットワークに参加させる |
| Nginx | `listen 80` だけにする。TLS、HTTPS転送、ACME、IP制限・Basic認証は削除 |
| Nginx | `allow 172.30.10.0/24; deny all;` を追加し、入口ネットワーク経由だけを受ける |
| Laravel | 信頼するプロキシに `172.30.10.0/24` を設定する（書き方は下記） |
| Laravel | `APP_URL` を `https://` のURLにする |

信頼するプロキシの書き方は、Laravelのバージョンで違います。

```php
// Laravel 10以前：app/Http/Middleware/TrustProxies.php
protected $proxies = '172.30.10.0/24';

// Laravel 11以降：bootstrap/app.php の withMiddleware の中
$middleware->trustProxies(at: '172.30.10.0/24');
```

ここが移行で一番間違えやすいところです。

- アプリのNginxから見た接続元は、利用者ではなくCaddyになります。**IP制限は必ずCaddy側へ移してください。**
- 内側のNginxにHTTPS転送が残っていると、リダイレクトがループします。
- `TrustProxies` を設定しないと、Laravelが `http://` のURLを生成します。

## 手順5：切り替えて確認する

先に **DNSのAレコード** を設定し、80番・443番が外部から届くことを確認します。そのうえで、保守時間に切り替えます。

1. 現在の設定と証明書をバックアップする
2. 旧構成を停止して80番・443番を空ける
3. アプリを `ports:` なしで起動する
4. Caddyを起動する

コピーした後に変わったファイル（アップロードやログなど）があれば、停止後に反映してから起動します。

```bash
cd /home/appuser/system && docker compose down          # 旧構成を停止する
cd /home/appuser/apps/catalog && docker compose up -d --build
cd /home/appuser/edge && docker compose up -d
docker compose logs -f caddy     # 証明書の取得ログを確認する
```

ステージングの証明書はブラウザーで警告が出ます。動作を確認できたら `acme_ca` の行を削除し、反映します。

```bash
docker compose exec caddy caddy validate --config /etc/caddy/Caddyfile
docker compose exec caddy caddy reload --config /etc/caddy/Caddyfile
```

確認項目：

- 正しい証明書でアプリが表示される
- `http://` が `https://` へ転送される
- 許可IPからは認証なし、それ以外はBasic認証になる
- ログイン、検索、APIが動き、リダイレクトがループしない
- 外部からアプリの内部ポートへ接続できない

安定したら、古いcertbotのタイマーと更新hookを停止します。戻すときに備え、確認が終わるまでは旧構成を残しておきます。

## アプリを追加する手順

2つ目以降は、毎回同じ手順です。

1. `docker network create --subnet 172.30.11.0/24 analytics_ingress`
2. `apps/analytics/` を作る（`ports:` なし、別名 `analytics-web`）
3. `analytics.example.com` のAレコードを追加し、名前解決を確認する
4. アプリを起動する
5. `edge/docker-compose.yml` に `analytics_ingress` を追記して `docker compose up -d`
6. `sites/analytics.caddy` を追加して、validate → reload

**証明書の作業はありません。** reloadすると、Caddyが自動で取得します。

手順5ではCaddyのコンテナが作り直されるため、全アプリが数秒止まります。保守時間に行いましょう。手順6のreloadだけなら止まりません。

サブドメインのDNS登録も減らしたい場合は、ワイルドカードのAレコード（`*.example.com`）が使えます。証明書は、この構成ではサブドメインごとに取得されます。

## 運用で気をつけること

- **監視**：外部から証明書の期限とHTTPの応答を定期的に確認し、失敗を通知する
- **バックアップ**：`caddy_data`、Caddyfile、各アプリの設定。`caddy_data` には秘密鍵が含まれる
- **リソース**：アプリごとにメモリーとCPUの上限を設定し、暴走が他に及ばないようにする
- **ログ**：各アプリのコンテナログもローテーションする
- **共通の弱点**：VPSやCaddyが止まると全アプリが止まる。重要度の高いアプリは別のサーバーも検討する
- **DB**：アプリごとに専用のDBユーザーを作り、権限を最小限にする

停止中のアプリがあってもCaddyは起動でき、そのアプリだけが `502` になります。

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。契約前に公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| Caddyと証明書 | 0円（ソフトウェアも証明書も無料） |
| VPS | 3〜4アプリならメモリー4GBが目安。月1,800〜3,500円程度（例：XServer VPSは12か月契約で1,800円、さくらのVPSは3,520円） |
| アプリの追加 | VPSのメモリーに収まる間は0円 |
| 初期の手間 | 中（L1からの移行作業） |

アプリを増やすほど、1アプリあたりの費用は下がります。その代わり、VPSやCaddyが止まると全アプリが止まります。

### モバイルアプリ・IoTで使う場合

- CaddyはWebSocketをそのまま転送できます
- MQTTのTCP接続（8883番）は、Caddyの通常の機能では扱えません。ブローカーのポートを直接公開するか、MQTT over WebSocket を使います

## まとめ

- Caddyを共通の入口にすると、証明書の取得・更新・反映の作業がなくなる
- アプリの追加は「ネットワーク、起動、DNS、サイト定義」の繰り返しになる
- アクセス制限と実IPの扱いは、移行時に必ず確認する
- 自動化しても、監視とバックアップは残る
