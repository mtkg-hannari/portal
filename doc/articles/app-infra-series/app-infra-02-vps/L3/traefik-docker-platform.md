---
title: Traefikで作る共有VPSのアプリ基盤（ラベルによる自動ルーティングと安全なデプロイ）
description: Traefikを共通の入口にして、アプリ側のラベルで公開設定を管理する構成を解説します。認証基盤、ステージング、デプロイと切り戻し、バックアップと監視まで扱います。
pubDate: 2026-11-29
category: Technology
draft: true
---

| レベル | 記事 |
| --- | --- |
| L1 | [NginxとDockerでアプリを1つ公開する](/journal/vps-docker-web-app-infra/) |
| L2 | [Caddyで複数のアプリを載せる](/journal/caddy-multi-app-hosting/) |
| **L3（この記事）** | Traefikでアプリ基盤を作る |
| L4 | [Kubernetes（k3s）で運用する](/journal/kubernetes-k3s-platform/) |

L1とL2は商品カタログを例にしました。L3とL4では、別のWebサービス（Next.js、Go、PostgreSQL）を例にします。

L2では、共通の入口を置き、アプリごとにサイト定義ファイルを追加しました。アプリやサービスが増えると、次の要求が出てきます。

- 公開設定を、入口ではなく **アプリのリポジトリで管理** したい
- 1つのホスト名の中で、パスごとに別のコンテナへ振り分けたい
- レート制限などを、サービス単位で付け外ししたい
- 本番と同じ構成のステージングを、同じサーバーに置きたい

この記事では **Traefik** を使った構成を、実際に作ったWebサービスをもとに解説します。

> ドメイン名などは説明用の値です。設定例は要点だけを抜き出しているため、そのままでは起動しません。本番に適用する前に検証環境で確認してください。

## Caddy構成との違い

| 観点 | L2：Caddy | L3：Traefik |
| --- | --- | --- |
| 公開設定の置き場所 | 入口側の `sites/*.caddy` | アプリ側の `docker-compose.yml`（ラベル） |
| アプリを追加するとき | 入口にネットワークを追記して再作成し、ファイルを追加して reload | アプリを起動すると自動で検出 |
| 入口のネットワーク | アプリごとに分離 | 共有ネットワーク1つ |
| 証明書 | 自動 | 自動 |
| 注意点 | 入口の設定変更が必要 | Dockerソケットの権限、名前の衝突 |

どちらが上ということではありません。アプリが少なく、設定を1か所で見たいならCaddyが分かりやすいです。アプリ側で公開設定まで完結させたいならTraefikが向いています。

## 全体像

```text
利用者 → Cloudflare（DNS / プロキシ）
              │ 443
              ▼
        ┌─ 共有Traefik ─┐
        └──┬─────┬─────┬┘      traefik-network（全アプリ共通）
           ▼     ▼     ▼
        Web    API    認証（ZITADEL + ログイン画面）
      Next.js   Go     │
                 └─────┤        internal（アプリ専用）
                       ▼
                  PostgreSQL    ← APIと認証だけが接続。入口ネットワークには参加させない
```

| ホスト名 | 転送先 |
| --- | --- |
| `app.example.com` | Web |
| `api.example.com` | API |
| `auth.example.com` | 認証サービス（パスでさらに振り分け） |

## Traefikの4つの部品

| 部品 | 役割 |
| --- | --- |
| entryPoint | 受け付けるポート（80、443） |
| router | どのリクエストを扱うか（ホスト名、パス） |
| middleware | 途中で行う処理（ヘッダー追加、レート制限、パス書き換え） |
| service | 転送先のコンテナとポート |

リクエストは `entryPoint → router → middleware → service` の順に流れます。

## 共有Traefikを用意する

Traefikは、特定のアプリに属さない独立したComposeプロジェクトにします。

`traefik/docker-compose.yml`：

```yaml
services:
  traefik:
    image: traefik:v3.7          # latest は使わず、確認した版に固定する
    restart: unless-stopped
    ports:
      - "80:80"
      - "443:443"
    environment:
      CF_DNS_API_TOKEN: ${CF_DNS_API_TOKEN}
    volumes:
      - ./traefik.yml:/traefik.yml:ro
      - ./letsencrypt:/letsencrypt
      - /var/run/docker.sock:/var/run/docker.sock:ro
    networks: [traefik-network]

networks:
  traefik-network:
    external: true
```

`traefik/traefik.yml`：

```yaml
entryPoints:
  http:
    address: ":80"
    http:
      redirections:
        entryPoint:
          to: https
          scheme: https
  https:
    address: ":443"

providers:
  docker:
    exposedByDefault: false      # 明示したコンテナだけを公開する
    network: traefik-network

certificatesResolvers:
  cloudflare:
    acme:
      email: admin@example.com
      storage: /letsencrypt/acme.json
      dnsChallenge:
        provider: cloudflare

log:
  level: INFO
```

```bash
docker network create traefik-network
docker compose config -q && docker compose up -d
```

### 証明書はDNS-01で取得する

DNS-01は、DNSにTXTレコードを作ってドメインの所有を確認する方式です。TraefikがDNSのAPIを使って自動で行います。

- CDNのプロキシを使っていても発行できる
- ワイルドカード証明書も取得できる
- APIトークンの権限は、**Zone: Read** と **DNS: Edit** にし、対象のゾーンに絞る

`acme.json` には秘密鍵が入ります。権限は `600` にし、消さないようにします。

### Dockerソケットに注意する

TraefikはDocker APIを読んでコンテナを検出します。ソケットを `:ro` でマウントしても、**APIの操作は制限されません**。Traefikが侵害されると、ホスト全体を操作される恐れがあります。

- ダッシュボードは無効にするか、認証を付ける（`api.insecure: true` は使わない）
- 必要なAPIだけを通す「ソケットプロキシ」の導入を検討する
- Traefikを定期的に更新する

## アプリ側：ラベルで公開する

公開設定はアプリの `docker-compose.yml` に書きます。

```yaml
name: myapp

services:
  api:
    image: myapp-api:${GIT_SHA:?}
    build: ./api
    restart: unless-stopped
    mem_limit: 256m
    healthcheck:
      test: ["CMD", "/usr/local/bin/api", "healthcheck"]
      interval: 10s
      start_period: 30s
    labels:
      - "traefik.enable=true"
      - "traefik.docker.network=traefik-network"
      - "traefik.http.routers.myapp-api.rule=Host(`api.example.com`)"
      - "traefik.http.routers.myapp-api.entrypoints=https"
      - "traefik.http.routers.myapp-api.tls.certresolver=cloudflare"
      - "traefik.http.routers.myapp-api.middlewares=myapp-headers,myapp-ratelimit"
      - "traefik.http.services.myapp-api.loadbalancer.server.port=8080"
      # ミドルウェアの定義
      - "traefik.http.middlewares.myapp-headers.headers.stsSeconds=31536000"
      - "traefik.http.middlewares.myapp-headers.headers.contentTypeNosniff=true"
      - "traefik.http.middlewares.myapp-headers.headers.frameDeny=true"
      - "traefik.http.middlewares.myapp-ratelimit.ratelimit.average=20"
      - "traefik.http.middlewares.myapp-ratelimit.ratelimit.burst=60"
    networks:
      edge:
      internal:
        aliases: [api.internal]

  web:
    image: myapp-web:${GIT_SHA:?}
    build: ./web
    restart: unless-stopped
    labels:
      - "traefik.enable=true"
      - "traefik.docker.network=traefik-network"
      - "traefik.http.routers.myapp-web.rule=Host(`app.example.com`)"
      - "traefik.http.routers.myapp-web.entrypoints=https"
      - "traefik.http.routers.myapp-web.tls.certresolver=cloudflare"
      - "traefik.http.services.myapp-web.loadbalancer.server.port=3000"
    networks: [edge, internal]

  postgres:
    image: postgres:17-alpine
    environment:
      POSTGRES_PASSWORD: ${POSTGRES_PASSWORD:?}
    volumes:
      - db-data:/var/lib/postgresql/data
    networks: [internal]          # ラベルなし = 公開しない

volumes:
  db-data:

networks:
  edge:
    external: true
    name: traefik-network
  internal:
    name: ${PREFIX:-myapp}-internal
```

ポイントは次のとおりです。

- どのサービスにも `ports:` を書かない
- データベースは内部ネットワークだけに参加させる
- `traefik.docker.network` で、Traefikがどのネットワーク経由で接続するかを指定する
- 秘密値は `.env`（権限 `600`、Git管理外）から、必要なコンテナにだけ渡す

共有ネットワークに参加するコンテナ同士は、互いに通信できます。ここがアプリごとに分離したL2との違いです。内部向けのAPIも認証を省かないでください。

### レート制限とクライアントのIPアドレス

CDNのプロキシを通すと、Traefikから見た送信元はCDNのIPアドレスになります。そのままでは、多くの利用者がまとめて制限されます。Cloudflareの場合は、利用者のIPが入るヘッダーを基準にできます。

```yaml
      - "traefik.http.middlewares.myapp-ratelimit.ratelimit.sourcecriterion.requestheadername=CF-Connecting-IP"
```

ただし、サーバーのIPに直接アクセスされると、このヘッダーは偽装できます。厳密にしたい場合は、443番への接続元をCDNのIPアドレス範囲に限定します（プロキシを通さないホスト名がある場合は、分けて考えます）。

## パスで振り分ける：認証サービスの例

認証基盤のZITADELは、1つのホスト名の中で、本体とログイン画面が別のコンテナです。Traefikでは、ルールと優先度（`priority`）で表現できます。

| 優先度 | 条件 | 転送先 | 処理 |
| --- | --- | --- | --- |
| 400 | `Path(/)` | ログイン画面 | ログイン画面のパスへ書き換え |
| 250 | `PathPrefix(/ui/v2/login)` | ログイン画面 | なし |
| 200 | `PathPrefix(/api)` | 本体 | `/api` を取り除く |
| 100 | 上記以外 | 本体 | なし |

```yaml
      # 本体はHTTP/2（暗号化なし = h2c）で転送する
      - "traefik.http.services.myapp-auth.loadbalancer.server.port=8080"
      - "traefik.http.services.myapp-auth.loadbalancer.server.scheme=h2c"
      # /api は取り除いて本体へ
      - "traefik.http.middlewares.myapp-auth-strip.stripprefix.prefixes=/api"
      - "traefik.http.routers.myapp-auth-api.rule=Host(`auth.example.com`) && PathPrefix(`/api`)"
      - "traefik.http.routers.myapp-auth-api.middlewares=myapp-auth-strip"
      - "traefik.http.routers.myapp-auth-api.service=myapp-auth"
      - "traefik.http.routers.myapp-auth-api.priority=200"
```

（`entrypoints` と `tls` の指定は省略しています。）

gRPCやHTTP/2を使うサービスをCDNのプロキシ経由にする場合は、CDN側の設定も必要です。検証できるまでは「DNSのみ」にしておく選択もあります。

## 同じサーバーにステージングを置く

Composeファイルを1つにして、変数で名前を分けます。本番とステージングの構成がずれにくくなります。

ここで注意するのは、**Traefikの名前空間と、共有ネットワークの名前解決はサーバー全体で共通** という点です。

| 衝突するもの | 起きること | 対策 |
| --- | --- | --- |
| router / service / middleware 名 | 定義が競合して正しく動かない | `${PREFIX}-api` のように接頭辞を付ける |
| 共有ネットワーク上のサービス名 | 本番のWebがステージングのAPIに接続し得る | 内部通信は内部ネットワークだけの別名を使う |
| 固定したネットワーク名 | 両環境が同じネットワークに入る | ネットワーク名にも接頭辞を付ける |
| `container_name` | 起動できない | 指定しない |

```yaml
      - "traefik.http.routers.${PREFIX:-myapp}-api.rule=Host(`${API_HOST:-api.example.com}`)"
```

| | 本番 | ステージング |
| --- | --- | --- |
| Composeプロジェクト | `myapp` | `myapp-stg` |
| ホスト名 | `api.example.com` | `api-stg.example.com` |
| データベースと秘密値 | 本番用 | 別に用意 |
| 起動 | 常時 | 確認するときだけ（メモリーの節約） |

## デプロイと切り戻し

アプリの更新は、スクリプトで同じ順番を繰り返します。

```text
① バージョン（コミットのSHA）を決める
② データベースをバックアップする
③ イメージをビルドする（タグ = バージョン）
④ マイグレーションを実行する
⑤ API → Web の順にコンテナを入れ替え、healthy を待つ
⑥ スモークテスト（公開URLと内部の疎通を確認する）
⑦ 失敗したら、直前のタグのイメージに戻す
```

次は③〜⑤の部分です。②のバックアップと⑥⑦は、前後に追加してください。

```bash
#!/usr/bin/env bash
set -euo pipefail          # 途中で失敗したら、そこで止める

GIT_SHA=$(git rev-parse --short HEAD)
export GIT_SHA
docker compose build api web
docker compose run --rm --no-deps api migrate up
docker compose up -d --no-deps --wait api
docker compose up -d --no-deps --wait web
```

守っていることは次のとおりです。

- **タグを `latest` にしない**。切り戻し先のイメージが分かるようにする
- **マイグレーションは旧版と互換にする**。切り戻しではデータベースを戻さない
- **データベースと認証基盤は、アプリのデプロイで作り直さない**
- **共有サーバーで `docker system prune` や `--remove-orphans` を使わない**

この方式は無停止ではありません。Dockerのヘルスチェックを設定したコンテナは、healthy になるまでTraefikの転送先になりません。1台構成で入れ替える間、数秒はエラーになります。それが許容できない場合は、新旧を並行して起動する方式が必要です。

同じComposeファイルと手順を、手元やCIで自己署名証明書のTraefikを使って実行すると、本番の前に失敗を見つけられます。

## バックアップと監視

| 対象 | 方法の例 |
| --- | --- |
| データベース | `pg_dump` を毎日実行し、restic で暗号化してサーバーの外へ保存 |
| 復元 | 手順書を作り、実際に復元して確かめる |
| 外形監視 | サーバーの外のサービスから公開URLを確認 |
| サーバー内の監視 | ディスク、メモリー、コンテナの状態、証明書の期限、バックアップの時刻 |
| 通知 | スマートフォンへのプッシュ通知など |
| 定期実行 | systemd timer。失敗も通知する |

CDNのプロキシを使うと、外から見える証明書はCDNのものです。**Traefikが持つ証明書の期限はサーバー内から確認** します。

## 共有Traefikの運用ルール

入口が止まると、すべてのアプリが止まります。

- 変更前に設定を退避し、`docker compose config -q` で確認する
- 必ず `docker compose up -d` で起動する（前面で起動して `Ctrl+C` すると停止する）
- ラベルの書き間違いはエラーで止まらないことがある。変更後はログと公開URLを確認する
- アプリの作業では、共有Traefikの設定を変更しない
- 版の固定と更新を、計画して行う

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。契約前に公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| VPS | 複数のサービスとステージングを載せるなら4〜8GB以上。4GBで月1,800〜3,500円程度、8GB以上は事業者の料金表で確認 |
| Traefik | 0円 |
| Cloudflare（DNS、プロキシ） | 無料プランで0円 |
| 認証基盤（ZITADELを自分で運用） | ソフトウェアは無料。メモリーを0.5〜1GBほど使う |
| 外部バックアップ（Cloudflare R2など） | 少量なら無料枠の範囲。超えた分は容量に比例 |
| 外形監視と通知 | 無料プランで0円から |
| 初期の手間 | 大（スクリプト、ステージング、監視の仕組み作り） |

ステージングを必要なときだけ起動すると、メモリーを節約でき、小さいプランのままで済みます。仕組みを作り終えれば、アプリを1つ追加するときの費用と手間は小さくなります。

### モバイルアプリ・IoTで使う場合

- Traefikは、TLSのSNIで振り分けるTCPルーターを持っています。入口に8883番を追加すれば、MQTT over TLS もブローカーへ振り分けられます
- モバイルアプリのAPIには、この記事のレート制限をそのまま使えます
- 古いバージョンのアプリが残るため、APIは互換性を保って更新します

## まとめ

| レベル | 構成 | 向いている状況 |
| --- | --- | --- |
| L1 | Nginx + certbot | アプリ1つ。仕組みを理解したい |
| L2 | Caddy | 複数アプリ。証明書の作業をなくしたい |
| L3 | Traefik | アプリごとに公開設定を管理し、環境やサービスが増える |
| L4 | Kubernetes（k3s） | 更新中の停止を減らし、通信を細かく制限したい |

Traefikは公開の手間を減らしてくれますが、共有する部分（名前、ネットワーク、Dockerソケット、入口そのもの）の約束事が重要になります。仕組みを増やすときは、ルールと復旧手順も一緒に整えましょう。
