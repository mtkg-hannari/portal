---
title: レンタルサーバー運用を仕組みにする（デプロイ・ステージング・cron・バックアップ）
description: 共用サーバーでも、手作業のアップロードをやめて、安全なデプロイ、確認環境、定期実行、バックアップを整える方法を解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

このシリーズは、国内の共用レンタルサーバーで、使える言語がPHPだけという前提で解説しています。

| レベル | 内容 |
| --- | --- |
| L1 | ドメイン、HTTPS、静的ページ、お問い合わせフォーム |
| L2 | データベースを使うPHPアプリと安全な配置 |
| **L3（この記事）** | デプロイの自動化、ステージング、バックアップ |

この記事は、**SSH、rsync、cronが使えるプラン** を前提にします。スクリプトは設計例です。必ず確認用の環境で試してから使ってください。

## 手作業のアップロードで起きること

- ファイルの上げ忘れや、古いファイルの残り
- 本番の設定ファイルの上書き
- 「何をいつ変えたか」が分からない

そこで、**Gitを正とし、決まったスクリプトで反映** します。

```text
手元（またはCI）
  Git → テスト → composer install → rsync（SSH）
                                      ▼
レンタルサーバー
  myapp-stg/ + 確認用の公開フォルダー   ← 先にここで確認
  myapp/     + 本番の公開フォルダー
```

## サーバーを環境ごとに分ける

サブドメイン（`stg.example.com`）を追加して、確認用の環境を作ります。

| 項目 | 本番 | 確認用 |
| --- | --- | --- |
| URL | `example.com` | `stg.example.com` |
| コード | `~/myapp` | `~/myapp-stg` |
| データベース | 本番用 | 別に作る |
| アクセス | 公開 | Basic認証で制限 |
| メール | 実際に送る | テスト用の宛先に固定 |

同じアカウント内の環境は、**完全には分離されません**。CPUや容量を共有し、一方のPHPから他方のファイルを読める場合があります。

### 読み込むコードを環境ごとに切り替える

L2の `index.php` は `../myapp` を固定で読み込みます。そのままでは、確認用の環境が **本番のコードを読み込んでしまいます**。パスを別のファイルに分けます。

```php
// public/index.php の $base の行を置き換える
$base = require __DIR__ . '/app-path.php';
```

`app-path.php` は、各環境の公開フォルダーに一度だけ手で作ります。Gitには入れません。

```php
<?php
return '/home/アカウント/myapp-stg';   // 本番では myapp
```

確認用の `.htaccess` にはBasic認証の設定を加え、こちらも手で管理します。下のスクリプトは、確認用の `.htaccess` を上書きしません。本番と共通の変更があるときは、手で反映してください。

## SSHの鍵を用意する

```bash
ssh-keygen -t ed25519 -f ~/.ssh/rental_deploy
```

公開鍵をサーバーに登録します。事業者によっては、鍵認証を設定してもパスワード認証が無効にならないため、**強いパスワードも維持** してください。

## デプロイのスクリプト

公開フォルダーとアプリ本体を分けた構成（L2）を前提にします。リポジトリには `app/`（非公開）と `public/`（公開）があるとします。

```bash
#!/usr/bin/env bash
set -euo pipefail

TARGET="${1:?usage: deploy.sh stg|prod [--run]}"
RUN="${2:-}"
HOST="rental"                         # ~/.ssh/config に定義した名前

case "$TARGET" in
  stg)  APP="myapp-stg"; PUB="stg-public" ;;   # 実際のパスに置き換える
  prod) APP="myapp";     PUB="www" ;;
  *)    echo "unknown target: $TARGET" >&2; exit 1 ;;
esac

# 未コミットの変更があれば止める
test -z "$(git status --porcelain)"

composer install --working-dir=app --no-dev --optimize-autoloader

OPTS=(-az --itemize-changes)
[[ "$RUN" == "--run" ]] || OPTS+=(--dry-run)

# サーバーにだけあるファイルは除外する（除外したものは削除もされない）
rsync "${OPTS[@]}" --delete \
  --exclude 'config/config.php' --exclude 'config/.htpasswd' --exclude 'storage/' \
  app/ "$HOST:$APP/"

# 公開フォルダーは --delete を使わない
PUB_OPTS=(--exclude 'app-path.php')
[[ "$TARGET" == "stg" ]] && PUB_OPTS+=(--exclude '.htaccess')
rsync "${OPTS[@]}" "${PUB_OPTS[@]}" public/ "$HOST:$PUB/"
```

```bash
bash deploy.sh stg          # まず何が変わるかを確認（実行しない）
bash deploy.sh stg --run    # 反映する
```

注意点は次のとおりです。

- **`--delete` は指定先を間違えると大量に消えます。** 毎回dry-runで確認します。
- 公開フォルダーには、事業者の設定ファイルや他のサイトがあることがあります。削除を伴う同期はしないでください。
- 反映中の数秒は、新旧のファイルが混在します。利用者の少ない時間に行います。
- PHPのキャッシュ（OPcache）のため、反映が少し遅れることがあります。

## 切り戻し

直前の版をGitのタグから取り出して、同じスクリプトで反映します。

```bash
git switch --detach v1.4.0
bash deploy.sh prod          # 差分を確認
bash deploy.sh prod --run
```

この方法でも、データベースは戻りません。**テーブルの変更は、旧版のコードでも動く形** にします（列の追加を先に行い、削除は後の版で行う）。また、公開フォルダーに追加したファイルは自動では消えません。

## CIから反映する

GitHub Actionsなどを使う場合は、次を守ります。

- 秘密鍵はCIの秘密情報の機能に保存する
- サーバーのホスト鍵を固定し、確認を無効にしない
- 本番への反映は、手動の承認を必要にする
- 事業者が海外からのSSHを制限している場合は、設定を確認する

## cronで定期実行する

```bash
# 実行するPHPのパスは事業者で異なるため、公式の説明で確認する
/usr/local/bin/php /home/アカウント/myapp/src/batch/daily.php >> /home/アカウント/myapp/storage/cron.log 2>&1
```

- バッチはコマンドラインからの実行だけを許可する（`if (PHP_SAPI !== 'cli') exit;`）
- 二重起動を防ぐ（`flock` など）
- 長時間の処理は、少しずつ分けて実行する

## バックアップ

事業者の自動バックアップがあっても、**自分でも別の場所に保存** します。保存期間や復元の条件は事業者で異なります。

```bash
#!/bin/sh
set -eu
umask 077
DIR="$HOME/backup"
mkdir -p "$DIR"
# 接続情報は ~/.my.cnf（権限600）に書き、コマンドラインに出さない
mysqldump --defaults-extra-file="$HOME/.my.cnf" --single-transaction --no-tablespaces DB名 \
  > "$DIR/db.sql.tmp"
gzip -c "$DIR/db.sql.tmp" > "$DIR/db-$(date +%Y%m%d).sql.gz"
rm "$DIR/db.sql.tmp"
find "$DIR" -name 'db-*.sql.gz' -mtime +14 -delete
```

このほか、アップロードされたファイルと設定ファイルも保存します。保存したデータは手元やクラウドストレージに取り出し、**復元できることを定期的に確認** します。

## 監視

- 外部の監視サービスで、トップページとお問い合わせの画面を確認する
- 容量、データベースのサイズ、エラーログを定期的に見る
- PHPのサポート期限を管理し、確認用の環境で先に切り替える

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。契約前に公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| 確認用の環境 | 同じ契約内のサブドメインなら0円（DB数、容量の範囲内） |
| CI（GitHub Actions） | 無料プランの実行時間の枠内なら0円 |
| バックアップの保存先 | 手元のPCなら0円。クラウドストレージなら数GBで月数十〜数百円 |
| 外形監視 | 無料プランのある監視サービスで0円から |
| 構築の手間 | 中（スクリプト、手順書、復元の練習） |

この段階で増えるのは、**費用よりも作業時間** です。手作業による事故の減少と比べて、どこまで仕組みにするかを決めます。

## 次の段階を考える目安

| 状況 | 検討する先 |
| --- | --- |
| 常駐処理やWebSocketが必要 | VPS、PaaS |
| PHP以外の言語を使いたい | VPS、PaaS、クラウド |
| アクセスの急増に備えたい | CDNの追加、クラウド |

共用サーバーで足りている間は、無理に移る必要はありません。
