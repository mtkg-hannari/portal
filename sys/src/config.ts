// ============================================================
//  お問い合わせフォームの送信先設定
// ============================================================
//
// サイトは静的ファイルとしてビルドし、フォームの受付だけを
// public/api/contact.php（さくらのレンタルサーバーの PHP）で行います。
// 受信するメールアドレスは、このファイルではなくサーバー上の
// ~/hannari-contact-config.php に設定します（contact-config.example.php 参照）。
//
// ■ FORM_ENDPOINT
//   フォームの内容を JSON で POST する先の URL です。
//   成功時は {"ok": true} を含む JSON が返る必要があります。
//   送信される JSON の形式:
//     { "name": string, "email": string, "company": string,
//       "topic": "software" | "consulting" | "other", "message": string,
//       "website": string（ボット対策の見えない欄。通常は空） }
//
// ■ CONTACT_EMAIL（mailto フォールバック）
//   FORM_ENDPOINT を空にした場合に使われます。ここにメールアドレスを
//   設定すると、送信ボタンでメールソフトが開き、入力内容が本文に
//   入った状態で送信できるようになります。アドレスは公開されます。
//
export const FORM_ENDPOINT: string = `${import.meta.env.BASE_URL}api/contact.php`;
export const CONTACT_EMAIL: string = "";
