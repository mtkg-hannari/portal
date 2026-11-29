---
title: VPS 1台でWebアプリを公開する基本構成（DNS・Nginx・Docker・HTTPS）
description: サブドメインのDNS設定から、VPS上のDockerでNginxとPHPを動かし、HTTPSで公開するまでの構成を、実例をもとに初心者向けに解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

社内向けの商品カタログのようなWebアプリを、VPS（仮想専用サーバー）1台で公開するには何が必要でしょうか。この記事では、実際の構成をもとに、利用者のブラウザーからアプリに届くまでの道のりを順番に説明します。

> この記事のドメイン名とIPアドレスは説明用の値です（`catalog.example.com`、`203.0.113.10`）。設定例は要点が分かるように簡略化しています。

## このシリーズ

VPSでアプリを公開する構成を、4段階で解説します。

| レベル | 記事 |
| --- | --- |
| **L1（この記事）** | NginxとDockerでアプリを1つ公開する |
| L2 | [Caddyで複数のアプリを載せる](/journal/caddy-multi-app-hosting/) |
| L3 | [Traefikでアプリ基盤を作る](/journal/traefik-docker-platform/) |
| L4 | [Kubernetes（k3s）で運用する](/journal/kubernetes-k3s-platform/) |

L1とL2は商品カタログ（Nuxt、Laravel、SQL Server）を例にします。L3とL4は別のWebサービス（Next.js、Go、PostgreSQL）が例です。

## 全体像

```text
利用者のブラウザー
   │  ① catalog.example.com のIPアドレスは？  → DNSサーバー
   │  ② 203.0.113.10 に HTTPS（443）で接続
   ▼
VPS（Ubuntu）
 └ Docker Compose
     ├ web     : Nginx（80 / 443）
     │             ├ 画面（Nuxtで生成した静的ファイル）
     │             └ /backend へのリクエストは backend へ
     └ backend : PHP-FPM + Laravel
                    │
                    ▼
              SQL Server（VPSの外にあるデータベース）
```

登場する役割は次のとおりです。

| 役割 | 使っているもの | 仕事 |
| --- | --- | --- |
| 名前解決 | DNS | ドメイン名をIPアドレスに変換する |
| サーバー | VPS（Ubuntu 24） | アプリを動かす土台 |
| 実行環境 | Docker Compose | NginxとPHPをコンテナとして起動する |
| Webサーバー | Nginx | HTTPSの受付、アクセス制限、振り分け |
| 画面 | Nuxt（静的ファイル） | ブラウザーに表示するHTML・JavaScript |
| API | Laravel（PHP） | データを検索して返す |
| データ | SQL Server | 商品データを保管する |
| 証明書 | Let's Encrypt（certbot） | HTTPSに必要な証明書を発行・更新する |

## 手順1：DNSにレコードを追加する

利用者はIPアドレスではなくドメイン名でアクセスします。そこで、サブドメインとVPSのIPアドレスを結び付ける **Aレコード** を、そのドメインを管理しているDNSサーバーに登録します。

| 項目 | 設定値 |
| --- | --- |
| ホスト名 | `catalog` |
| 種別 | `A` |
| 値 | `203.0.113.10`（VPSのグローバルIPv4アドレス） |
| TTL | `3600`（秒） |

操作の流れは次のとおりです。画面の名称はDNSサービスによって異なります。

1. ドメインのネームサーバーがどこかを確認する（`nslookup -type=NS example.com`）
2. そのDNSサービスの管理画面で、DNSレコードの設定を開く
3. 上の表の内容でAレコードを追加する
4. 反映されたかを確認する

```bash
nslookup catalog.example.com
# Address: 203.0.113.10 が返れば成功
```

注意点は3つです。

- **登録する場所はネームサーバー側** です。ドメインを取得した会社と、DNSを管理している会社が違うことがあります。
- 反映には時間がかかることがあります。以前の結果がTTLの時間だけキャッシュされるためです。
- DNSで指定できるのはIPアドレスまでです。ポート番号やURLのパスは指定できません。振り分けはサーバー側のNginxが担当します。

## 手順2：Docker Composeでコンテナを分ける

VPSに直接NginxやPHPをインストールせず、コンテナとして動かします。設定がファイルに残るので、同じ環境を作り直しやすくなります。

```yaml
services:
    backend:
        container_name: php
        build:
            context: .
            dockerfile: ./docker/php/Dockerfile
            target: prod
        volumes:
            - ./src/backend/:/var/www/html/backend
        user: www-data

    web:
        container_name: nginx
        build:
            context: .
            dockerfile: ./docker/nginx/Dockerfile
        ports:
            - "80:80"
            - "443:443"
        depends_on:
            - backend
        volumes:
            - ./src/:/var/www/html
            - ./docker/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro
            - ./conf/.htpasswd:/etc/nginx/.htpasswd:ro
            - /home/appuser/certs:/etc/nginx/certs:ro
```

ポイントは次のとおりです。

- 外部に公開するのは `web` の80番と443番だけです。`backend` はComposeの内部ネットワークで `web` からのみ呼び出します。
- 証明書とパスワードファイルは、読み取り専用（`:ro`）で、公開フォルダーの外に置きます。
- PHPのイメージには、SQL Serverに接続するためのMicrosoft ODBCドライバーと `sqlsrv` / `pdo_sqlsrv` 拡張を追加しています。

この構成のファイルは `/home/appuser/system` に置きます。コンテナを起動する **前に**、Basic認証のパスワードファイルを作ります。ファイルが無いまま起動すると、同じ名前のディレクトリが作られてしまいます。

```bash
cd /home/appuser/system
sudo apt install -y apache2-utils
mkdir -p conf
htpasswd -c conf/.htpasswd staff     # パスワードの入力を求められる
chmod 644 conf/.htpasswd             # Nginxが読めるようにする
```

## 手順3：Nginxで受付と振り分けをする

Nginxの設定は2つの `server` ブロックに分かれます。

### 80番（HTTP）：HTTPSへ案内する

```nginx
server {
    listen 80;
    server_name catalog.example.com;

    # 証明書の発行・更新で使うパス
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/html;
    }

    location / {
        return 301 https://catalog.example.com$request_uri;
    }
}
```

### 443番（HTTPS）：画面とAPIを返す

```nginx
server {
    listen 443 ssl http2;
    server_name catalog.example.com;

    ssl_certificate     /etc/nginx/certs/fullchain.pem;
    ssl_certificate_key /etc/nginx/certs/privkey.pem;
    ssl_protocols       TLSv1.2 TLSv1.3;

    root  /var/www/html;
    index index.html;

    # 許可したIPアドレス、またはBasic認証のどちらかで利用できる
    satisfy any;
    allow 198.51.100.20;   # 会社の固定IPなど
    deny  all;
    auth_basic "basic authentication";
    auth_basic_user_file /etc/nginx/.htpasswd;

    location /backend {
        try_files $uri/backend/public $uri/backend/public/ /backend/public/index.php?$query_string;
    }

    # PHPとして実行するのは、Laravelの入口だけ
    location = /backend/public/index.php {
        fastcgi_pass  backend:9000;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    # ほかのPHPファイルは、実行も表示もしない
    location ~ \.php$ {
        return 404;
    }

    # .env などのドットファイルは誰にも見せない
    location ~ /\.(?!well-known) {
        satisfy all;
        deny all;
    }
}
```

- **画面** は、Nuxtで生成した静的ファイルをNginxがそのまま返します。
- **API** は、`/backend` で始まるリクエストをLaravelの入口（`index.php`）に渡し、FastCGIで `backend` コンテナの9000番に処理させます。
- `backend:9000` の `backend` はComposeのサービス名です。コンテナ同士は名前で通信できます。
- `satisfy any` は「どちらか一方を満たせばよい」という意味です。両方を必須にする場合は `satisfy all` にします。
- `\.php$` のようにまとめて実行を許可すると、`vendor/` などにあるPHPファイルもURLから実行できてしまいます。そのため、入口の1ファイルだけを指定しています。

## 手順4：HTTPSの証明書を設定する

無料のLet's Encryptを使います。発行時には「そのドメインを本当に管理しているか」を確認するため、Let's Encryptが80番ポートの `/.well-known/acme-challenge/` にアクセスします。そのため、**手順1のDNS設定が終わってから** 実行します。

証明書がまだ無い状態で443番の設定を有効にすると、Nginxは起動できません。そのため、次の順番で進めます。

1. `default.conf` に80番の設定だけを書いて起動する
2. 証明書を取得する
3. 証明書をコピーする（snap版Dockerの場合）
4. 443番の設定を追加する

### 1. 80番だけで起動する

```bash
cd /home/appuser/system
docker compose up -d --build
```

### 2. 証明書を取得する

```bash
sudo apt install -y certbot

# まずは --dry-run でテストする
sudo certbot certonly --webroot -w /home/appuser/system/src \
  -d catalog.example.com --dry-run

# 成功したら本番の証明書を取得する
sudo certbot certonly --webroot -w /home/appuser/system/src \
  -d catalog.example.com
```

証明書の確認用パスは、80番の `server` ブロックがそのまま返します。80番にはアクセス制限がないため、追加の設定は要りません。

### 3. 証明書をコピーする（snap版Docker）

Dockerをsnapでインストールした場合、コンテナから `/etc/letsencrypt` が読めません。そこで、証明書をホームディレクトリ配下にコピーしてからマウントします。

更新のたびに自動でコピーするよう、certbotのdeploy hook（`/etc/letsencrypt/renewal-hooks/deploy/`）にスクリプトを置き、実行権限を付けます。

```bash
#!/bin/sh
set -e
SRC=/etc/letsencrypt/live/catalog.example.com
DST=/home/appuser/certs
install -d -m 755 "$DST"
install -m 644 "$SRC/fullchain.pem" "$DST/fullchain.pem"
install -m 600 "$SRC/privkey.pem"   "$DST/privkey.pem"
/snap/bin/docker exec nginx nginx -s reload
```

スクリプトを `/etc/letsencrypt/renewal-hooks/deploy/copy-and-reload.sh` として保存します。これは証明書の更新時に実行されるものなので、初回は手動で一度実行します。

```bash
sudo chmod 755 /etc/letsencrypt/renewal-hooks/deploy/copy-and-reload.sh
sudo /etc/letsencrypt/renewal-hooks/deploy/copy-and-reload.sh
```

### 4. 443番の設定を追加する

`default.conf` に443番の `server` ブロックを追加して、Nginxを再起動します。

```bash
cd /home/appuser/system
docker compose restart web
docker compose logs --tail 20 web    # エラーがないことを確認する
docker exec nginx nginx -t
```

## 手順5：動作を確認する

| 確認すること | コマンド | 期待する結果 |
| --- | --- | --- |
| DNS | `nslookup catalog.example.com` | VPSのIPアドレス |
| 転送 | `curl -I http://catalog.example.com` | `301` でHTTPSへ |
| HTTPS | `curl -I https://catalog.example.com` | 許可IPなら `200`、それ以外は `401` |
| 自動更新 | `sudo certbot renew --dry-run` | 成功する |

`--dry-run` ではdeploy hookは実行されません。コピーと反映は、手順4のようにスクリプトを直接実行して確認します。

接続がタイムアウトする場合は、VPS事業者のパケットフィルターで80番・443番が開いているかを確認してください。

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。契約期間、キャンペーン、税込・税抜の表示で変わります。契約前に公式の料金ページで確認してください。

### 初期費用

| 項目 | 目安 |
| --- | --- |
| VPSの初期費用 | 国内の主なVPSは0円のことが多い（契約時に確認） |
| ドメイン | 年1,000〜4,000円程度 |
| 証明書（Let's Encrypt） | 0円 |
| 構築の手間 | 中（Linux、Docker、Nginxの知識が必要） |

### 月額（ランニングコスト）

| 項目 | 目安 |
| --- | --- |
| メモリー2GBのVPS | 月1,000〜1,800円程度（例：XServer VPSは36か月契約で990円から、月払いで1,496円。さくらのVPSの石狩リージョンは1,738円） |
| データベース | この例ではVPSの外にある既存のSQL Serverを使うため、別途 |
| バックアップ | スナップショットなどのオプション料金（事業者による） |

合計は月1,200〜2,000円程度です。ただし、OSの更新や証明書の確認などの **運用作業** が、費用とは別に毎月かかります。小さな構成では、この作業時間が最も大きなコストになりがちです。

### モバイルアプリ・IoTで使う場合

- 常時接続を扱えます。MQTTブローカー（Mosquittoなど）やWebSocketのサーバーを同じVPSに置けます
- 機器や利用者が増えても料金は定額ですが、接続数とメモリーが増えると上位プランが必要になります
- プッシュ通知は、FCMやAPNsを呼び出す処理をアプリ側に作ります

## まとめ

- DNSのAレコードで、サブドメインをVPSに向ける
- Docker Composeで、Nginx（受付）とPHP（処理）を分ける
- 外部に公開するのは80番と443番だけにする
- Let's Encryptで証明書を取得し、更新とコピーまで自動化する

「DNS → サーバー → Webサーバー → アプリ → データベース」の順に追うと、不具合が起きたときもどこを調べればよいかが分かりやすくなります。
