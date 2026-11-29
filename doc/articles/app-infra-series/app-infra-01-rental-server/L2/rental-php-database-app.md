---
title: レンタルサーバーでPHPとデータベースのアプリを安全に動かす
description: 公開フォルダーの外にコードと設定を置く構成を中心に、共用サーバーでMySQLを使うPHPアプリを安全に公開する方法を解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

このシリーズは、国内の共用レンタルサーバーで、使える言語がPHPだけという前提で解説しています。

| レベル | 内容 |
| --- | --- |
| L1 | ドメイン、HTTPS、静的ページ、お問い合わせフォーム |
| **L2（この記事）** | データベースを使うPHPアプリと安全な配置 |
| L3 | デプロイの自動化、ステージング、バックアップ |

> 設定例は要点を示すもので、そのままで完成するアプリではありません。パスは自分の契約環境に置き換えてください。

## 基本方針：公開するものは最小限

```text
/home/アカウント/
  myapp/                  ← 公開されない場所
    src/                  # PHPのクラスや関数
    templates/
    config/
      config.php          # DBの接続情報
    vendor/               # Composerのライブラリ
    storage/              # ログ、アップロードされたファイル
  www/                    ← 公開フォルダー（名前は事業者による）
    index.php             # 唯一の入口
    .htaccess
    assets/
```

設定ファイルやログを公開フォルダーに置くと、設定の誤り1つで中身が見えてしまいます。外に置けば、URLでは届きません。

## 入口を1つにする

`.htaccess`：

```apache
Options -Indexes

RewriteEngine On
RewriteCond %{HTTPS} !=on
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]

# 実在しないパスは index.php に渡す
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [L]

# 念のため、ドットファイルは拒否する
<FilesMatch "^\.">
  Require all denied
</FilesMatch>
```

`.well-known` 配下はSSLの確認などに使われます。ディレクトリの扱いを変えるときは、影響を確認してください。

`index.php`：

```php
<?php
declare(strict_types=1);

$base = __DIR__ . '/../myapp';

require $base . '/vendor/autoload.php';
$config = require $base . '/config/config.php';

ini_set('display_errors', '0');      // 利用者にエラーの詳細を見せない
ini_set('log_errors', '1');
ini_set('error_log', $base . '/storage/php-error.log');

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

match ($path) {
    '/'      => require $base . '/src/pages/home.php',
    '/items' => require $base . '/src/pages/items.php',
    default  => http_response_code(404),
};
```

## 設定とデータベース接続

管理画面でデータベースと専用ユーザーを作り、`config/config.php` に接続情報を書きます。このファイルはGitに入れません。

```php
<?php
return [
    'dsn'      => 'mysql:host=DBサーバー名;dbname=DB名;charset=utf8mb4',
    'user'     => 'DBユーザー名',
    'password' => 'パスワード',
];
```

```php
$pdo = new PDO($config['dsn'], $config['user'], $config['password'], [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
```

共用サーバーでは、データベースのホスト名が `localhost` ではないことがあります。管理画面の表示を使ってください。

## 安全に書くための4つの基本

### 1. SQLは値を分けて渡す

```php
$stmt = $pdo->prepare('SELECT id, name FROM items WHERE category_id = ?');
$stmt->execute([$categoryId]);
```

### 2. 画面に出すときはエスケープする

```php
<?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>
```

### 3. 更新する操作にはCSRF対策を入れる

```php
// フォーム表示時
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

// 受信時
if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
    http_response_code(403);
    exit;
}
```

### 4. パスワードはハッシュで保存する

```php
$hash = password_hash($password, PASSWORD_DEFAULT);   // 登録時
$ok   = password_verify($password, $hash);            // ログイン時
```

ログイン機能では、`session_start()` の前にCookieの属性を指定し、ログイン成功時にセッションIDを作り直します。

```php
session_set_cookie_params(['secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
session_start();
// ログイン成功時
session_regenerate_id(true);
```

自分で認証を作るのは難しいため、実績のあるフレームワークの利用も検討してください。

## ファイルのアップロードを受ける場合

- 保存先は公開フォルダーの外にし、配信はPHPを通す
- ファイル名は利用者の指定を使わず、自分で生成する
- 拡張子だけでなく、`finfo` で内容の種類を確認する
- サイズと件数を制限する

## 管理画面を追加で守る

```apache
AuthType Basic
AuthName "Admin"
AuthUserFile /home/アカウント/myapp/config/.htpasswd
Require valid-user
```

`.htpasswd` も公開フォルダーの外に置きます。これはログイン機能の代わりではなく、追加の守りです。

## フレームワークを使う場合

LaravelなどのPHPフレームワークは、次の条件を確認してから使います。

| 確認すること | 理由 |
| --- | --- |
| PHPのバージョンと拡張モジュール | フレームワークの要件を満たす必要がある |
| 公開フォルダーの指定 | `public/` の中身だけを公開する |
| SSHとComposer | なければ手元でインストールして `vendor/` をアップロードする |
| 常駐プロセス | キューのワーカーは常駐できないことが多い。cronでの処理に置き換える |

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。契約前に公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| 初期費用 | L1と同じ（サーバーは0円、ドメイン代のみ） |
| データベース | プランに含まれ、追加費用なし（個数に上限。さくらのスタンダードは50個） |
| 月額 | L1と同じ（月500〜990円程度） |
| 追加になり得るもの | 容量や性能が足りないときの上位プラン、有料のバックアップオプション、外部のメール送信サービス |
| 構築の手間 | 中（アプリの作り込みが中心） |

### モバイルアプリ・IoTで使う場合

- スマートフォンアプリ向けのJSON APIを、PHPとMySQLで作れます。ログインには、Cookieではなくトークンを使う設計が必要です
- 共用サーバーには、負荷や同時接続数の制限があります。利用者が増える見込みなら、VPSやBaaSを最初から検討します
- 機器から毎分データを書き込むような用途には向きません

## まとめ

- 公開フォルダーには入口と画像などだけを置く
- 設定、ログ、ライブラリ、アップロードは外に置く
- SQL、出力、CSRF、パスワードの4点は必ず対策する
