---
title: 証明書は正しいのに ⓘ が出る：iPhoneのChromeとPWAのService Worker
description: HTTPSのPWAで、iPhoneのChromeだけアドレスバーにⓘが出ました。サーバーを疑い、キャッシュを疑って一度外し、Service Workerを画面の読み込みから外して解決するまでの記録です。
pubDate: 2026-12-13
category: Technology
draft: false
---

ログインすると、アドレスバーの左に小さな **ⓘ** が現れる。ログイン画面にはなかったのに。

会員専用のPWAを作っていて、こんな報告を受けました。起きるのはiPhoneのChromeだけで、Androidでは起きません。利用者から見れば「このサイト、大丈夫？」と感じる表示です。

結論を先に書くと、証明書にも通信にも問題はなく、**Service Workerが画面の読み込みに応答していたこと**が引き金でした。この記事では、遠回りした分も含めて順に紹介します。

> ドメインは説明用の値（`example.com`）に置き換えています。内容は2026年12月時点の確認です。原因の一部は推定なので、本文で区別して書きます。

## 構成

- フロントエンド: React + Vite、`vite-plugin-pwa`（中身はWorkbox）
- バックエンド: 同じオリジンで `/api/*` とSPAを配信
- ログイン: LINEログイン（リダイレクトで行って戻る方式）

## まずサーバーを疑う

「安全でない」ように見えるなら、最初に確かめるのはTLSです。

```bash
curl -sSI https://app.example.com/
curl -sSI http://app.example.com/
echo | openssl s_client -connect app.example.com:443 -servername app.example.com 2>/dev/null \
  | openssl x509 -noout -dates -ext subjectAltName
```

証明書は有効期限内で、名前も一致。`http://` は `https://` へ転送され、HSTSもあります。CSPは `default-src 'self'` なので、外部の `http://` の読み込みもありません。サーバー側は白でした。

## 手がかりは「ログイン前には出ない」

ログインの前後で何が違うのでしょうか。画面を開くたびの流れはこうです。

```text
/login
 └ /api/auth/line/start      → 302でLINEへ
     └ LINEの認可画面
         └ /api/auth/line/callback → 302でアプリへ
             └ /home（SPAの画面）
```

初めて開いた画面は、まだService Workerの管理下にありません。ログインして戻ってくる頃には、Service Workerが動き始めています。

## Service Workerは「間に入る」

Service Workerは、ブラウザーの中でページとサーバーの間に立つプログラムです。`fetch` イベントで `event.respondWith()` を呼ぶと、応答はService Workerから渡されます。画面を開くリクエスト（`request.mode === 'navigate'`）も例外ではありません。

```text
respondWithを呼ぶ   : ブラウザー ← Service Worker ←（キャッシュ or fetch）← サーバー
呼ばない            : ブラウザー ←──────────────────────── サーバー
```

SPAのPWAでは、オフラインでも起動できるように、画面の読み込みには保存した `index.html` を返すのが定番です。`vite-plugin-pwa` の `navigateFallback` がこれです。

## 1回目の修正：はずれ

私の最初の推定はこうでした。

> キャッシュから返した画面には、証明書の情報がない。だからⓘが出る。

そこで、画面は必ずネットワークから取得し、失敗したときだけ保存した画面を返すようにしました。配置した結果は、**変化なし**。

見落としは単純です。ネットワークから取り直しても、**画面を渡しているのはService Workerのまま**でした。「キャッシュか、ネットワークか」ではなく、「Service Workerが応答するか、しないか」で分ける必要があったのです。

WebKitにも、Service Workerが応答した画面に証明書の情報が付かない不具合の記録があります（[Bug 206403](https://bugs.webkit.org/show_bug.cgi?id=206403)）。そこでは、キャッシュの応答も、Service Worker内で `fetch` した応答も対象でした。1回目の実装の前にここまで調べていれば、と思います。

なお、この不具合は2020年に修正済みとされています。今回の表示がその残りなのか、iOS版Chrome（内部はWebKit）側の判定なのかは、私には分かりませんでした。

また、1回目の確認では、端末が新しいService Workerに切り替わっていたかを確かめていませんでした。新しい版が待機したままでは、直しても効きません。画面にビルド日時を出しておくと、この確認が楽になります。

## 2回目の修正：iPhoneでは何もしない

最終的な方針は、**iPhone・iPadでは、通信できるときは画面の読み込みに応答しない**、です。Androidは問題がないので、オフライン対応をそのまま残します。

```ts
VitePWA({
  workbox: {
    navigateFallback: null, // index.htmlを返す既定のルートを消す
    directoryIndex: null,   // プリキャッシュが「/」に応答しないようにする
    runtimeCaching: [
      {
        // APIは保存しない。ただしAppleの端末の画面遷移（ログインの戻り先など）は素通し
        urlPattern: ({ request, url, sameOrigin }) =>
          sameOrigin &&
          /^\/api(\/|$)/.test(url.pathname) &&
          !(
            request.mode === 'navigate' &&
            /iPhone|iPad|iPod|Macintosh(?!.*(Chrome|Firefox|Edg)\/)/.test(self.navigator.userAgent)
          ),
        handler: 'NetworkOnly',
      },
      {
        // 画面の遷移。Appleの端末では、オフラインのときだけ応答する
        urlPattern: ({ request, url, sameOrigin }) =>
          sameOrigin &&
          request.mode === 'navigate' &&
          !/^\/api(\/|$)/.test(url.pathname) &&
          (!self.navigator.onLine ||
            !/iPhone|iPad|iPod|Macintosh(?!.*(Chrome|Firefox|Edg)\/)/.test(self.navigator.userAgent)),
        handler: 'NetworkOnly',
        options: { precacheFallback: { fallbackURL: 'index.html' } },
      },
    ],
  },
})
```

これでiPhoneのChromeから、ⓘが消えました。

どのルートにも当たらないリクエストでは、Workboxは `respondWith()` を呼びません。つまり「何もしないルート」は書かず、**条件をfalseにする**のがポイントです。

## ハマりどころ

### ルートの関数は、外の変数を使えない

`urlPattern` の関数は、ソースの文字列のまま `sw.js` に書き写されます。正規表現を定数にまとめると、ビルドは通っても実行時に動きません。上のコードで同じ正規表現を2回書いているのはこのためです。

### iPadは「Macintosh」と名乗ることがある

iPadはパソコン版表示だと、UAに `iPad` が入りません。`Chrome/` などを含まない `Macintosh` も対象にしています。MacのSafariも一緒に対象になりますが、同じWebKitなので受け入れました。

### NetworkOnlyにタイムアウトは指定できない

`vite-plugin-pwa` の既定の方式（`generateSW`）では、`NetworkOnly` に `networkTimeoutSeconds` を付けるとビルドが失敗します。電波が弱いときに待たせたくない場合は、プラグインで打ち切ります。

```ts
plugins: [
  {
    requestWillFetch: async ({ request, state }) => {
      const abort = new AbortController()
      if (state) state.timer = setTimeout(() => abort.abort(), 5000)
      return new Request(request, { signal: abort.signal })
    },
    fetchDidSucceed: async ({ response, state }) => {
      clearTimeout(state?.timer)
      if (response.status >= 500) throw new Error('server error') // 保存した画面に切り替える
      return response
    },
  },
],
```

## 引き換えにしたもの

iPhone・iPadでは、サーバーの停止中や電波が弱いときに、アプリの画面ではなくブラウザーのエラー画面が出ます。`navigator.onLine` は「ネットワークにつながっているか」を示すだけで、サーバーに届くことまでは分かりません。

オフラインのときは今も保存した画面を返すので、その場面ではⓘが出るかもしれません。ここは未確認です。

## 確かめ方

ルートの条件は、UAを指定したChromiumで自動確認できます。

```js
const browser = await chromium.launch({ args: ['--user-agent=' + iphoneUA] })
const page = await browser.newPage()
await page.goto(base)
await page.evaluate(() => navigator.serviceWorker.ready)
await page.reload()
const res = await page.goto(base + '/home')
console.log(res.fromServiceWorker()) // iPhoneのUAならfalse
```

ただし、これで分かるのは「条件どおりに分岐したか」だけです。ⓘが出るかどうかはWebKitの話なので、最後は実機で確かめます。

## まとめ

- ⓘが出ても、通信が危険とは限りません。まず証明書、転送、混在コンテンツを確かめます。
- Service Workerが応答した画面は、キャッシュでもネットワークでも「Service Worker経由」です。
- iOSだけの表示の問題なら、iOSだけ画面の読み込みから外す、という選択があります。オフライン対応との引き換えです。
- 直したつもりの版が端末で動いているかを、先に確かめます。
