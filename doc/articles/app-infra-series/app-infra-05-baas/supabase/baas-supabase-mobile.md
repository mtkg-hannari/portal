---
title: Supabaseでモバイルアプリのバックエンドを作る（認証・RLS・リアルタイム・費用）
description: SupabaseのPostgreSQLと行単位の権限（RLS）を使い、Flutterのモバイルアプリから安全にデータを読み書きする構成と、関数、バックアップ、費用を解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

BaaSシリーズのSupabase編です。全体の考え方は[BaaSの記事](/journal/baas-overview/)を参照してください。

> 設定例は要点を示すもので、実際の動作確認はしていません。料金と制限は2026年11月時点の情報です。

## 全体像

```text
Flutterアプリ ──（公開用キー＋利用者のトークン）──→ Supabase（東京）
                                                    ├ Auth（ログイン）
                                                    ├ PostgreSQL ＋ RLS
                                                    ├ Storage（画像）
                                                    ├ Realtime（変更の通知）
                                                    └ Edge Functions（秘密の処理）
```

## 手順1：プロジェクトを作る

1. プロジェクトのリージョンに **東京（Northeast Asia (Tokyo)）** を選ぶ
2. データベースのパスワードを保存する
3. ログインの方法（メール、Google、Appleなど）を設定する
4. アプリに入れるのは、URLと **公開用のキー**（publishable / anon）だけにする

管理者用のキー（secret / service_role）はRLSを無視できます。アプリ、機器、Gitには絶対に入れません。

## 手順2：テーブルとRLSを作る

```sql
create table public.notes (
  id         bigint generated always as identity primary key,
  user_id    uuid not null default auth.uid() references auth.users (id) on delete cascade,
  body       text not null check (char_length(body) <= 2000),
  created_at timestamptz not null default now()
);

-- RLSを有効にする（有効にしないと、公開用キーで誰でも読み書きできる）
alter table public.notes enable row level security;

create policy "own notes: select" on public.notes
  for select to authenticated
  using ((select auth.uid()) = user_id);

create policy "own notes: insert" on public.notes
  for insert to authenticated
  with check ((select auth.uid()) = user_id);

create policy "own notes: delete" on public.notes
  for delete to authenticated
  using ((select auth.uid()) = user_id);
```

- RLSを有効にしてポリシーを書かないと、誰も読み書きできません。これが安全な初期状態です
- 更新を許可する場合は、`using` と `with check` の両方を書きます
- 管理画面のセキュリティの診断（Advisors）で、RLSの漏れを確認します

テーブルの変更は、管理画面ではなくマイグレーションのファイルで管理します。

```bash
supabase init
supabase start                       # 手元でDockerを使って起動
supabase migration new create_notes  # SQLを書く
supabase db reset                    # 手元で適用して確認
supabase link --project-ref <ID>
supabase db push                     # 本番に適用
```

## 手順3：アプリから使う（Flutter）

```dart
import 'package:supabase_flutter/supabase_flutter.dart';

Future<void> main() async {
  await Supabase.initialize(
    url: 'https://<プロジェクトID>.supabase.co',
    anonKey: '<公開用のキー>',
  );
  runApp(const MyApp());
}

final supabase = Supabase.instance.client;

Future<void> signIn(String email, String password) =>
    supabase.auth.signInWithPassword(email: email, password: password);

Future<List<Map<String, dynamic>>> loadNotes() =>
    supabase.from('notes').select().order('created_at', ascending: false).limit(50);

Future<void> addNote(String body) =>
    supabase.from('notes').insert({'body': body});   // user_id はDB側で自動設定

// 変更をリアルタイムで受け取る（RLSで許可された行だけ届く）
Stream<List<Map<String, dynamic>>> watchNotes() =>
    supabase.from('notes').stream(primaryKey: ['id']).order('created_at');
```

読み込みには必ず件数の上限（`limit`）を付け、ページ分けをします。

## 手順4：秘密の処理は関数に置く

決済や外部APIのキーを使う処理は、アプリに書かず、**Edge Functions** に置きます。

```bash
supabase functions new notify
supabase secrets set EXTERNAL_API_KEY=...
supabase functions deploy notify
```

プッシュ通知は、Supabaseには標準でありません。データベースの変更をきっかけに関数を呼び、FCMやAPNsへ送る構成にします。

## 手順5：本番の前に確認すること

| 項目 | 内容 |
| --- | --- |
| RLS | すべての公開テーブルで有効か。別の利用者のデータが読めないことを、実際に試したか |
| Storage | バケットごとのポリシーを書いたか。公開バケットにしていないか |
| 認証 | メールの確認、パスワードの条件、リダイレクト先のURLの許可 |
| 送信メール | 標準のメール送信は試用向け。本番は自分のSMTP（メール送信サービス）を設定する |
| バックアップ | プランの自動バックアップの期間を確認。必要なら時点を指定した復元（追加料金）や自分での `pg_dump` |
| アカウントの削除 | アプリ内から削除でき、関連データも消えるか |

## 費用の目安

> 為替（1ドル=150円で換算）で変わります。公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| 初期費用 | 0円（アプリの配布にはApple年$99、Google Play 1回$25） |
| Free | $0。DB 500MB、月5万人のアクティブユーザー。**1週間アクセスがないと停止** |
| Pro | 月$25（約3,750円）から。DB 8GB、月10万人、計算資源のクレジット$10（最小の構成1つ分）を含む |
| 超過分 | 計算資源の増強、DBの容量、転送量、利用者数が上限を超えた分 |
| 構築の手間 | 小〜中（RLSの設計とテスト） |

- Proの月額が組織ごとかプロジェクトごとかは、資料によって説明が分かれています。複数のプロジェクトを持つ場合は、公式の料金ページで確認してください
- 本番と検証でプロジェクトを分けると、その分の計算資源の費用がかかります
- 利用者が少ないうちは、Proの月$25でほぼ足ります

## まとめ

- アプリに入れるのは公開用のキーだけ。守りはRLSで行う
- テーブルの変更はマイグレーションで管理する
- 秘密の処理とプッシュ通知は関数に置く
- 本番はProプランを前提にし、バックアップの条件を確認する
