# 「翌日また出題する」を Rust で書く。laravel-rust 製の英語学習アプリの復習設計

金曜の23時55分に “My cat sleep on my keyboard.” と答えて、三単現の s を落とした。土曜の朝、もう一度この問題を解きたい。「次回は24時間後」と実装すると、猫が戻ってくるのは土曜の深夜です。

英検向けの学習アプリを作り、`eigo.hannari.app` へのデプロイを進めています。サーバーに使っているのは Rust のクレート `laravel-rust` です。この記事では一回の誤答を追いかけながら、復習のルールを Rust の型でどう表し、どこで PostgreSQL の行に書き戻すかを見ていきます。

## PHP 版 Laravel の経験で、どこまで読めるか

PHP で Laravel を使ってきた人なら、最初に開くのは `sys/laravel/src/routes/web.rs` がおすすめです。たとえば回答を送るルートを PHP で表すと、こんな形です（比較用の擬似例）。

```php
Route::middleware(['auth', 'role:student'])
    ->post('/api/attempts', [AttemptController::class, 'store']);
```

Eigo の Rust 側で同じ一本を抜き出すとこうなります。

```rust
route.middleware(Authenticate).group(|route| {
    route.middleware(require_role(Role::Student)).group(|route| {
        route.post("/api/attempts", api::answer);
    });
});
```

`|route| { ... }` は引数を一つ受け取るクロージャーです。外側でログインを要求し、内側で生徒ロールを要求する構造は PHP と同じ。行き先の `api::answer` は関数そのものなので、名前を変えて参照元の修正を忘れるとコンパイル時に分かります。

次に `src/http/handlers/api.rs` を開くと、コントローラーの引数に相当する部分が見つかります。

```rust
pub async fn answer(
    user: Authenticated<User>,
    Valid(form): Valid<AnswerForm>,
) -> laravel::Result<Json<Value>>
```

PHP で `$request->user()` を呼ぶところは、認証済みの `user` を引数として受け取っています。`Valid(form)` はラッパーから中身を取り出す Rust のパターンです。ここでフォームを受け取った後も、選択肢番号が0〜3に収まるか、回答時間が負になっていないかはハンドラーで検査します。整数として読めることと、四択の答えとして有効なことは別々の条件です。

処理の中心は `match rounds::answer(user.id, input).await? { ... }` という一行。`.await` で非同期処理の結果を受け取り、外側の `Result` がエラーなら `?` が呼び出し元へ返します。成功側にも「回答を受理した」「該当ラウンドがない」という業務上の結果があり、ここは `match` で JSON や 404 に変換します。PHP のコントローラーで例外ハンドラーに任せていた失敗と、自分で HTTP 応答を選んでいた失敗を思い浮かべると読みやすいです。

## 手元で一つ仕様を変えてみる

Eigo のリポジトリで Docker Compose と GNU Make が使えるなら、次の手順で開発環境を起動できます。Windows では Makefile が想定している Git Bash を使います。

```bash
cd sys
make up
make logs
```

初回は開発コンテナがアプリキーの準備、フロントエンド依存の導入、マイグレーションを行います。起動後は `http://localhost:8000/login` が入口です。`make logs` はログを追い続けるので、別のターミナルを同じ `sys` ディレクトリで開きます。

```bash
make sh
# ここからはアプリコンテナ内の /app
cargo test --lib learning::review
```

仕様変更の練習には「最初の復習に正解したら、次は3日後から2日後へ」がちょうどいい大きさです。`src/learning/review.rs` のテストで段階2の期待値を `due(2, 2)` に変え、上のコマンドでもう一度実行します。現行コードが3日後を返す差分を確認したら、`INTERVALS_DAYS` を `[1, 2, 7, 14]` に変え、配列自体を検査するテストの期待値も更新します。DB に保存済みの期日はこの変更だけでは動きません。新しい間隔が効くのは、次に回答して期日を計算したときです。

## 「いつ答えたか」を「何日に答えたか」に変換する

`src/learning/day.rs` では、日本時間の暦日を表す小さな型を定義しています。以下は実装の抜粋です。

```rust
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Hash)]
pub struct Day(pub i64);

impl Day {
    pub fn from_unix_seconds(seconds: i64) -> Day {
        Day((seconds + JST_OFFSET_SECONDS).div_euclid(SECONDS_PER_DAY))
    }

    pub fn plus(self, days: i64) -> Day {
        Day(self.0 + days)
    }
}
```

まず Unix 秒に9時間分を足し、86,400で割って日番号にします。ここで効くのが `div_euclid` です。たとえば日本時間の1970年1月1日午前0時の1秒前は、オフセットを足すと `-1` 秒。Rust の整数除算では `-1 / 86_400` が `0` になりますが、`div_euclid` なら前日を表す `-1` が得られます。

復習の判定は `due_day <= today`。金曜の23時55分に求めた `today.plus(1)` は土曜を指すので、土曜の午前0時には出題対象です。日曜までアプリを開き忘れても、この比較なら問題は復習に残ります。

## 卒業した問題に「次の出題日」を持たせるか

`src/learning/review.rs` が返す値は、次の二通りです。

```rust
pub enum ReviewOutcome {
    Active { step: u8, due_day: Day },
    Graduated,
}
```

`Active` を返すコードには、段階と期日の両方が要ります。`Graduated` にはどちらのフィールドもありません。「卒業済みだけど明日が期日」という値を、この関数の戻り値として組み立てることはできません。一方、`step` 自体は `u8` なので、段階が1〜4に収まることまでは型で保証していません。

| 今回の回答 | 関数が返す結果 |
| --- | --- |
| 通常ラウンドで不正解、または復習のどの段階でも不正解 | 段階1、翌日が期日 |
| 段階1・2・3の復習で正解 | 次の段階へ進み、それぞれ回答日の3・7・14日後が期日 |
| 段階4の復習で正解 | 卒業 |
| 通常ラウンドで正解 | 復習予定の変更なし |

最後の行があるので、通常ラウンド用の関数は `Option<ReviewOutcome>` を返します。猫の問題が通常ラウンドにもう一度出て、今度は正解したとしても、そこで返るのは `None`。「明日の復習予定を消す」と「予定に触らない」を取り違えずに済みます。

## データベースの行は、まず借りて、次に使う

保存を引き受けるのは `src/actions/rounds.rs` の非同期関数 `update_review` です。ユーザーと問題の組み合わせで未卒業の行を検索し、その結果を `open` に入れます。次は実装から判定部分を抜き出して整形したものです。

```rust
let outcome = match (&open, mode) {
    (Some(item), AttemptMode::Review) => {
        Some(review::on_review_answer(item.step as u8, correct, today))
    }
    _ => review::on_round_answer(
        open.as_ref().map(|i| i.step as u8),
        correct,
        today,
    ),
};
```

ここでの `&open` は小さくても大事です。段階を読むだけの判定では行を借用し、直後の `match (outcome, open)` で所有権を使います。結果が `Active` なら、既存行がある場合は段階と期日を更新し、なければ行を作成します。`Graduated` なら既存行に卒業時刻を記録します。判定のためにモデルを `clone()` する必要はありません。

この境界で `today: Day` を渡しているおかげで、学習ルールのテストでは時計も PostgreSQL も用意せずに済みます。実際の単体テストは、日付を固定して全段階から翌日に戻れることを確かめています。

```rust
for step in 1..=4 {
    assert_eq!(on_review_answer(step, false, TODAY), due(1, 1));
}
```

ここで `due(1, 1)` は「段階1、`TODAY.plus(1)` が期日」という期待値を作るテスト用関数です。日本時間の午前0時をまたぐテストは `day.rs` に置いています。片方が落ちたとき、調べる対象が日付の変換なのか復習の段階なのか、切り分けられます。

## PHP 版 Laravel から見た Rust の利点とコスト

| 開発中の場面 | Rust で助かるところ | 引き受けるコスト |
| --- | --- | --- |
| DB の値を読む | モデルの `graduated_at: Option<Timestamp>` を見るだけで、未卒業なら空になると分かる | `Some` と `None` を扱う。DB の段階は `i16`、学習ロジックは `u8` なので、型をまたぐ値の範囲にも気を配る |
| 復習の状態を増やす | データ付きの `enum` で、状態ごとに必要な値を決められる。全列挙した `match` なら分岐漏れをコンパイラーが指摘する | 保存処理のように `_ => {}` がある箇所では、新しい状態もそこに入る。仕様を増やしたら保存までテストしたい |
| モデルを読み、更新する | 読み取りに借用を使うと、モデルを複製せずに同じ行を更新まで渡せる | PHP で同じモデル変数を続けて使っていた箇所でも、Rust では値を渡すか参照を渡すかを決める。特に `Option` の中身を取り出す箇所で差が出る |
| バックエンドを配る | Cargo.lock に基づいて組み立てた実行ファイルを、そのまま本番イメージへ運べる | PHP ファイルを編集して次のリクエストを試す感覚に比べ、Rust の変更には再コンパイルが入る。初回ビルドと日々の差分ビルドを分けて考えたい |

既存の PHP アプリを持っている場合、移行見積もりで先に数えたいのは Composer パッケージと自作 Artisan コマンドです。このアプリのバックエンドは Cargo でビルドする Rust プログラムなので、PHP のサービスプロバイダーやパッケージをそのまま登録することはできません。Eigo は `laravel-rust` を `=0.3.0` に固定しています。慣れた Laravel の機能名を見つけたら、必要な動作がそのバージョンでも揃うかを確かめる作業が加わります。

復習のように状態と境界条件を列挙できる機能では、この手間と引き換えに何を得たかが見えやすいです。一方、既存の PHP パッケージが業務の大半を担う管理画面なら、その連携を作り直す費用のほうが判断を左右しそうです。この記事で確認できる利点はコード上のものです。回答 API の速度を比べるには、同じ DB・同じデータでリクエスト全体を測る必要があります。

## Docker に詰めるときは、バイナリの取り出し先に注意する

本番用 Dockerfile では、Node.js でフロントエンドをビルドし、Rust のステージでは次の処理を実行します。

```dockerfile
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/usr/local/cargo/git \
    --mount=type=cache,target=/src/target \
    cargo build --release --locked \
 && mkdir -p /out && cp target/release/eigo /out/eigo
```

`--locked` は、依存関係の解決に `Cargo.lock` の変更が必要ならビルドを失敗させます。もうひとつの読みどころは最後の `cp`。ここでは `target` が BuildKit のキャッシュマウントなので、中の成果物を後続ステージから直接コピーする前提にはできません。同じ `RUN` のうちに実行ファイルを `/out/eigo` に取り出すと、最終ステージの `COPY --from=build /out/eigo /app/eigo` で受け取れます。

## 次はメール送信を設定する

復習のお知らせはメールで届ける方針にしました。次の作業は、Eigo から自分のテスト用受信箱まで、まず一通を通すことです。開発用の `.env.example` は `MAIL_MAILER=log`。ここで文面を確認できても、受信箱への配信はまだ確かめられません。

送信には、ログイン確認メール用の設計ですでに候補に挙げている Amazon SES を使う予定です。PHP 版 Laravel の経験者にとって、この設定で気をつけたいのは、実行時とビルド時の両方に作業がある点です。

1. SES で送信元ドメインを検証し、テスト用受信箱にコンソールから一通送ります。これでアプリを介さずに、送信元と宛先の準備を確認できます。
2. Rust 側では `laravel-rust` の `ses` feature を有効にして、本番用イメージを再ビルドします。Cargo の feature はコンパイル時に決まるので、稼働時に `MAIL_MAILER=ses` を設定するだけでは、この手順を代替できません。
3. 実行環境に送信元・SES のリージョン・認証情報を設定し、今度はアプリから同じ受信箱に送ります。受信したメールの差出人と本文を確認できたら、復習期日の判定と送信処理をつなぎます。

最後に試したいのは、寝る前にわざと三単現の s を落とし、翌日のメールをきっかけに “My cat **sleeps** on my keyboard.” と答えること。ここまで通れば、猫一匹で復習の往復を確認できます。
