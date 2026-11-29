---
title: IoTのバックエンドを設計する（機器の認証・MQTT・データ量と費用の見積もり）
description: センサーなどの機器からデータを集めるバックエンドを、規模に応じた3つの構成で解説します。機器ごとの資格情報、通信が切れたときの対応、データ量と月額費用の見積もり方も扱います。
pubDate: 2026-11-29
category: Technology
draft: true
---

BaaSシリーズのIoT編です。全体の考え方は[BaaSの記事](/journal/baas-overview/)を参照してください。

> 設定例は要点を示すもので、実際の動作確認はしていません。料金は2026年11月時点の情報をもとにした概算です。

## 規模に応じた3つの構成

| 構成 | 向いている規模 | 流れ |
| --- | --- | --- |
| A. HTTPSでBaaSに送る | 数台〜数百台、送信は数分に1回 | 機器 → HTTPS → BaaSの関数 → DB → アプリ |
| B. MQTTブローカーを自分で動かす | 数百台程度まで、費用を定額にしたい | 機器 → MQTT（VPS上のMosquittoなど） → 保存処理 → DB |
| C. マネージドのIoTサービス | 台数が多い、機器の管理機能が欲しい | 機器 → AWS IoT Coreなど → ルール → DB・関数 |

```text
A:  機器 ─HTTPS→ Edge Function ─→ PostgreSQL ─Realtime→ アプリ
B:  機器 ─MQTT/TLS→ ブローカー（VPS） ─→ 保存用プログラム ─→ DB
C:  機器 ─MQTT/TLS→ AWS IoT Core ─ルール→ Lambda / DynamoDB / S3
```

MQTTは、小さな機器向けの軽い通信方式です。接続を保ったまま、機器への指示（コマンド）も送れます。HTTPSは仕組みが分かりやすく、送信の間隔が長いなら十分です。

## 機器の資格情報

**最も大切なのは、機器ごとに別の資格情報を持たせること** です。

- 全機器で同じキーを使うと、1台が盗まれただけで全体が危険になる
- 管理者用のキー（Supabaseのservice_roleなど）を、機器のプログラムに入れない
- 1台ずつ無効にできるようにする
- MQTTやAWS IoT Coreでは、機器ごとの **クライアント証明書（X.509）** を使う
- 機器が送れる宛先（トピック）を、その機器の分だけに制限する

## 構成Aの例：SupabaseのEdge Functionで受ける

機器ごとのトークンを発行し、DBにはハッシュだけを保存します。

```sql
create table public.devices (
  id         uuid primary key default gen_random_uuid(),
  owner_id   uuid not null references auth.users (id),
  name       text not null,
  token_hash text not null unique,      -- 機器のトークンのSHA-256
  active     boolean not null default true,
  last_seen  timestamptz
);

create table public.readings (
  device_id   uuid not null references public.devices (id) on delete cascade,
  measured_at timestamptz not null,
  value       double precision not null,
  primary key (device_id, measured_at)  -- 同じ測定の再送を重複させない
);

alter table public.devices  enable row level security;
alter table public.readings enable row level security;

-- アプリの利用者は、自分の機器のデータだけ読める
create policy "owner reads devices" on public.devices
  for select to authenticated using ((select auth.uid()) = owner_id);
create policy "owner reads readings" on public.readings
  for select to authenticated using (
    exists (select 1 from public.devices d
            where d.id = device_id and d.owner_id = (select auth.uid()))
  );
```

受け取る関数（`supabase/functions/ingest/index.ts`）：

```typescript
import { createClient } from "npm:@supabase/supabase-js@2";

// 関数の中でだけ使う管理者用のキー（機器には渡さない）
const admin = createClient(
  Deno.env.get("SUPABASE_URL")!,
  Deno.env.get("SUPABASE_SERVICE_ROLE_KEY")!,
);

async function sha256(text: string): Promise<string> {
  const buf = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(text));
  return Array.from(new Uint8Array(buf), (b) => b.toString(16).padStart(2, "0")).join("");
}

Deno.serve(async (req) => {
  if (req.method !== "POST") return new Response("Method Not Allowed", { status: 405 });

  const token = req.headers.get("x-device-token") ?? "";
  const { data: device } = await admin
    .from("devices").select("id")
    .eq("token_hash", await sha256(token)).eq("active", true)
    .maybeSingle();
  if (!device) return new Response("Unauthorized", { status: 401 });

  const body = await req.json().catch(() => null);
  const value = Number(body?.value);
  const measuredAt = new Date(body?.measured_at ?? Date.now());
  if (!Number.isFinite(value) || Number.isNaN(measuredAt.getTime())) {
    return new Response("Bad Request", { status: 400 });
  }

  const { error } = await admin.from("readings").upsert(
    { device_id: device.id, measured_at: measuredAt.toISOString(), value },
    { onConflict: "device_id,measured_at", ignoreDuplicates: true },
  );
  if (error) return new Response("Error", { status: 500 });

  await admin.from("devices").update({ last_seen: new Date().toISOString() }).eq("id", device.id);
  return new Response(null, { status: 204 });
});
```

```bash
# 機器は利用者のログインを持たないため、関数のJWT確認を外す
supabase functions deploy ingest --no-verify-jwt
```

JWTの確認を外した関数は、URLを知っていれば誰でも呼べます。トークンの確認を関数の中で必ず行い、送信回数の制限も検討します。

## 通信が切れることを前提にする

- 機器は送れなかったデータを保存し、つながったら再送する
- 再送で重複しないよう、機器ID＋測定時刻などで一意にする（上の例の主キー）
- 機器の時計はずれることがある。時刻の同期（NTP）と、受信時刻の記録を両方行う
- 一定時間データがない機器を検知する（上の例の `last_seen`）

## 機器への指示とファームウェアの更新

- 指示を送るなら、MQTT（機器ごとのトピック）やAWS IoT CoreのDevice Shadowが向いている
- HTTPSの構成では、機器が定期的に「指示がないか」を問い合わせる
- ファームウェアの更新（OTA）は署名付きにし、失敗したら元に戻れるようにする

## データ量を先に見積もる

100台が1分ごとに1件送る場合：

```text
100台 × 60回 × 24時間 × 30日 ＝ 月 約432万件
1件100バイトでも 月 約430MB（索引を含めると、さらに増える）
```

- Supabaseの無料プラン（DB 500MB）は、約1か月で足りなくなります
- 古いデータは、1時間ごとの平均などに **まとめてから削除** する仕組みを最初に作ります
- 機器側で数件をまとめて送ると、通信と書き込みの回数を減らせます

## 費用の目安

> 為替（1ドル=150円で換算）で変わります。公式の料金ページと計算ツールで確認してください。

上の「100台・1分ごと（月約432万件）」の場合：

| 構成 | 月額の目安 | 費用が増える要因 |
| --- | --- | --- |
| A. Supabase | Pro 月$25 ＋ 関数の呼び出しとDB容量の超過分 | 呼び出し回数、DBの容量 |
| A. Firebase（Firestore） | 無料枠（1日2万件）を超えた約370万件の書き込みで、月$3〜7程度 ＋ 保存量 | 書き込みと読み取りの回数 |
| B. VPS＋Mosquitto | VPSの月額（1,000〜2,000円程度）のみ | 台数が増えたときのメモリーとCPU |
| C. AWS IoT Core | 接続時間（100台×月43,200分）とメッセージ数による従量 ＋ 保存先の費用 | メッセージ数（5KBごとに1件と数える） |

### 初期費用

| 項目 | 目安 |
| --- | --- |
| 機器（マイコン、センサー） | 1台数千円〜（用途による） |
| 通信 | Wi-Fiなら0円。モバイル回線ならIoT向けSIMの月額（例：SORACOM。料金は公式で確認） |
| 構築の手間 | 中〜大（機器のプログラム、資格情報の配布、再送の設計） |

- 送信の間隔を1分から5分にすると、回数による費用はほぼ5分の1になります
- 台数が少ないうちはA、費用を定額にしたいならB、台数が多く管理機能が必要ならCが目安です

## まとめ

- 機器ごとに別の資格情報を持たせ、1台ずつ止められるようにする
- 通信が切れることと、再送による重複を前提に設計する
- 「台数 × 送信回数」でデータ量と費用を最初に見積もる
- 古いデータをまとめて削除する仕組みを、最初から用意する
