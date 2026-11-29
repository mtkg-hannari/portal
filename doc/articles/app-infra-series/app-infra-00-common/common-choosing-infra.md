---
title: アプリの公開先をどう選ぶか（レンタルサーバー・VPS・クラウド・PaaS・BaaSの費用と手間の比較）
description: 5種類のインフラを、初期費用、月額、構築と運用の手間、モバイルアプリやIoTへの向き不向きで比較し、規模と目的に合った選び方を解説します。シリーズ全体の入口の記事です。
pubDate: 2026-11-29
category: Technology
draft: true
---

アプリを公開する場所は、大きく5種類あります。この記事は、各シリーズの入口として、費用と手間を中心に比較します。

> 金額は2026年11月時点の公開情報をもとにした、小さなアプリの場合の概算です。為替（1ドル=150円で換算）、契約期間、利用量で大きく変わります。詳しくは各記事と公式の料金ページを確認してください。

## シリーズの一覧

| シリーズ | 記事 |
| --- | --- |
| 共通の話題 | この記事、[費用の管理](/journal/common-cost-management/)、[DNSとドメイン](/journal/common-dns-domain/)、[メールの送信](/journal/common-email-delivery/)、[バックアップと復元](/journal/common-backup-restore/)、[監視](/journal/common-monitoring/)、[セキュリティの基本](/journal/common-security-basics/)、[モバイル・IoTのバックエンド](/journal/common-mobile-iot-backend/) |
| レンタルサーバー（PHP） | [L1 サイトの公開](/journal/rental-php-first-site/)、[L2 DBを使うアプリ](/journal/rental-php-database-app/)、[L3 デプロイと運用](/journal/rental-php-deploy-operations/) |
| VPS | [L1 Nginx](/journal/vps-docker-web-app-infra/)、[L2 Caddy](/journal/caddy-multi-app-hosting/)、[L3 Traefik](/journal/traefik-docker-platform/)、[L4 Kubernetes](/journal/kubernetes-k3s-platform/) |
| クラウド | [L1 仮想サーバー](/journal/cloud-basics-single-vm/)、[L2 コンテナとDB](/journal/cloud-containers-managed-db/)、[L3 サーバーレス](/journal/cloud-serverless-architecture/)、[L4 IaCと運用](/journal/cloud-iac-cicd-operations/) |
| PaaS | [比較](/journal/paas-overview/)、[Vercel](/journal/paas-vercel-nextjs/)、[Cloudflare](/journal/paas-cloudflare-workers/)、[Render](/journal/paas-render-web-service/) |
| BaaS | [比較](/journal/baas-overview/)、[Supabase](/journal/baas-supabase-mobile/)、[Firebase](/journal/baas-firebase-mobile/)、[IoT](/journal/baas-iot-backend/) |

## 費用と手間の比較

| 種類 | 初期費用 | 月額の目安 | 構築の手間 | 運用の手間 |
| --- | --- | --- | --- | --- |
| レンタルサーバー | ドメイン代のみ | 500〜990円 | 小 | 小 |
| VPS | ドメイン代のみ | 1,000〜3,500円 | 中〜大 | 大 |
| クラウド（仮想サーバー） | ドメイン代のみ | 2,300〜3,800円 | 中 | 大 |
| クラウド（コンテナ＋マネージドDB） | ドメイン代のみ | 17,000〜20,000円 | 大 | 中 |
| クラウド（サーバーレス） | ドメイン代のみ | 0〜数百円（利用が少ない場合） | 中 | 小〜中 |
| PaaS | ドメイン代のみ | 750〜3,000円 ＋ DB | 小 | 小 |
| BaaS | ドメイン代のみ | 0〜3,750円 ＋ 従量 | 小〜中 | 小 |

月額だけで比べないでください。**構築と運用の作業時間** が、小さな構成では最も大きなコストになります。たとえば、VPSは月額が安い代わりに、OSの更新や障害対応を自分で行います。

### 総額で考える

```text
総額 ＝ 初期費用 ＋（月額 × 利用する月数）＋ 構築の作業時間 ＋（運用の作業時間 × 月数）
```

## モバイルアプリ・IoTへの向き不向き

| 種類 | モバイルアプリのAPI | 常時接続（WebSocket） | IoT（MQTT） | プッシュ通知 |
| --- | --- | --- | --- | --- |
| レンタルサーバー | △ 小規模なら可 | × | × | 外部サービスと組み合わせ |
| VPS | ○ | ○ | ○ 自分で運用 | 自分で実装 |
| クラウド | ○ | ○ | ○ 専用サービスあり | 専用サービスあり |
| PaaS | ○ | △ サービスによる | × | 外部サービスと組み合わせ |
| BaaS | ○ APIを書かずに済む | ○ リアルタイム機能 | △ HTTPSで受ける | ○ Firebaseは標準 |

## 選び方の流れ

```text
静的サイトや小さなPHPのアプリ？ ─────────────→ レンタルサーバー
モバイルアプリで、認証とデータの保存が中心？ ───→ BaaS
Webアプリを手軽に公開したい？ ────────────→ PaaS
複数のアプリを定額で、自分で管理できる？ ──────→ VPS
規模の拡大、細かい権限、IoTの専用機能が必要？ ──→ クラウド
```

迷ったら、**小さく始めて、困ったら移る** のがおすすめです。そのために、データを取り出せるか、独自の機能にどれだけ依存するかを、最初に確認しておきます。

## まとめ

- 月額だけでなく、構築と運用の作業時間を含めた総額で比べる
- モバイルアプリはBaaSやPaaS、IoTはVPSやクラウドの専用サービスが選びやすい
- 小さく始めて、移れるように作っておく
