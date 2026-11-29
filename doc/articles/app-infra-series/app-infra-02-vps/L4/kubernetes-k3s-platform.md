---
title: Kubernetes（k3s）で作るアプリ基盤（宣言的な管理と安全な更新）
description: Docker ComposeとTraefikの構成をKubernetesに置き換える考え方を解説します。k3s、証明書の自動化、ローリング更新、通信制限、環境分離、バックアップまで扱います。
pubDate: 2026-11-29
category: Technology
draft: true
---

| レベル | 記事 |
| --- | --- |
| L1 | [NginxとDockerでアプリを1つ公開する](/journal/vps-docker-web-app-infra/) |
| L2 | [Caddyで複数のアプリを載せる](/journal/caddy-multi-app-hosting/) |
| L3 | [Traefikでアプリ基盤を作る](/journal/traefik-docker-platform/) |
| **L4（この記事）** | Kubernetes（k3s）で運用する |

この記事は、L3と同じWebサービス（Next.js、Go、PostgreSQL）を例にします。L3では、1台のサーバーに複数のサービスと環境を載せました。この構成を続けると、次のような限界が見えてきます。

- アプリの入れ替え中に、数秒のエラーが出る
- デプロイや切り戻しのスクリプトを、自分で保守し続ける
- 共有ネットワーク内のコンテナ同士が、自由に通信できる
- サーバーを増やしたくても、Composeは1台が前提

**Kubernetes** は、「あるべき状態」をファイルで宣言し、その状態を維持し続ける仕組みです。この記事では、軽量な配布版の **k3s** を使います。

> ドメイン名などは説明用の値です。設定例は要点を抜き出した設計の例で、実機での動作確認はしていません。検証環境で確認してから使ってください。

## 先に確認：本当に必要か

| 状況 | おすすめ |
| --- | --- |
| サーバー1台、アプリが数個、数秒の停止は許容できる | L2・L3のDocker Composeで十分 |
| 更新中も止めたくない、通信を細かく制限したい | Kubernetesを検討する |
| サーバーの故障でも止めたくない | 複数ノード、または各クラウドのマネージドKubernetesを検討する |

重要な注意があります。**サーバー1台のKubernetesは、冗長化にはなりません。** サーバーが止まれば、すべて止まります。また、Kubernetes自体がメモリーとCPUを使い、覚えることも増えます。

## Composeとの対応

| Compose + Traefik | Kubernetes | 役割 |
| --- | --- | --- |
| `services:` の1項目 | Deployment | コンテナを指定の数だけ動かす |
| サービス名での名前解決 | Service | 固定の名前で接続できるようにする |
| Traefikのラベル | Ingress / Gateway API | 外部からの振り分け |
| Traefikの `certificatesResolvers` | cert-manager | 証明書の取得と更新 |
| `.env` | Secret / ConfigMap | 設定値と秘密値 |
| `volumes:` | PersistentVolumeClaim | データの保存 |
| 内部ネットワーク | NetworkPolicy | 通信の許可と禁止 |
| Composeプロジェクト | Namespace | 環境やアプリの区切り |
| `healthcheck:` | readiness / liveness probe | 状態の確認 |

最小の実行単位は **Pod**（1つ以上のコンテナ）です。Deploymentが、Podの数と更新を管理します。

## 全体像

```text
利用者 → DNS / CDN
            │ 443
            ▼
  ┌──────────────── k3s クラスター ────────────────┐
  │  Traefik（Ingress）   cert-manager（証明書）      │
  │       │                                           │
  │  namespace: myapp                                 │
  │   ├ web  (Pod × 2)                                │
  │   ├ api  (Pod × 2)                                │
  │   └ postgres (Pod × 1 + ディスク)                  │
  │                                                   │
  │  namespace: myapp-stg（同じ構成のステージング）      │
  └───────────────────────────────────────────────────┘
```

L3の認証サービスも同じ考え方で載せられますが、この記事ではWeb、API、データベースに絞ります。

## 手順1：k3sをインストールする

k3sには、Ingress用のTraefik、簡易ロードバランサー、ローカルディスクのストレージが最初から入っています。

```bash
curl -sfL https://get.k3s.io | \
  INSTALL_K3S_VERSION="<確認したバージョン>" sh -s - server --secrets-encryption

sudo k3s kubectl get nodes     # Ready になれば成功
```

- **80番・443番はk3sのTraefikが使います。** L3のTraefikが動いているサーバーには、そのまま入れないでください。別のサーバーに構築し、確認後にDNSを切り替えます。
- Kubernetes APIの **6443番はインターネットに公開しない** でください。管理はVPNやSSH経由にします。

HTTPをHTTPSへ転送する設定は、k3sの `HelmChartConfig` で追加します。

```yaml
apiVersion: helm.cattle.io/v1
kind: HelmChartConfig
metadata:
  name: traefik
  namespace: kube-system
spec:
  valuesContent: |-
    additionalArguments:
      - "--entrypoints.web.http.redirections.entrypoint.to=websecure"
      - "--entrypoints.web.http.redirections.entrypoint.scheme=https"
```

## 手順2：証明書を自動化する（cert-manager）

cert-managerは、証明書の取得と更新を行うコンポーネントです。公式手順でインストールしたあと、発行元（ClusterIssuer）を登録します。例はCloudflareのDNS-01です。

```bash
# APIトークンの権限は Zone: Read と DNS: Edit にし、対象のゾーンに絞る
kubectl create secret generic cloudflare-token \
  -n cert-manager --from-file=token=./cloudflare-token.txt
```

```yaml
apiVersion: cert-manager.io/v1
kind: ClusterIssuer
metadata:
  name: letsencrypt
spec:
  acme:
    server: https://acme-v02.api.letsencrypt.org/directory
    email: admin@example.com
    privateKeySecretRef:
      name: letsencrypt-account
    solvers:
      - dns01:
          cloudflare:
            apiTokenSecretRef:
              name: cloudflare-token
              key: token
```

試すときは、`server` をLet's Encryptのステージング環境にします。

## 手順3：アプリを宣言する

最初に、アプリを入れるNamespaceを作ります。以降の `-n myapp` は、このNamespaceがないと失敗します。

```bash
kubectl create namespace myapp
```

### DeploymentとService

```yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: api
spec:
  replicas: 2
  selector:
    matchLabels: { app: api }
  strategy:
    rollingUpdate:
      maxSurge: 1          # 先に新しいPodを1つ増やす
      maxUnavailable: 0    # 使えるPodを減らさない
  template:
    metadata:
      labels: { app: api }
    spec:
      containers:
        - name: api
          image: registry.example.com/myapp/api:1a2b3c4   # latest は使わない
          ports:
            - containerPort: 8080
          envFrom:
            - secretRef: { name: api-secret }
          readinessProbe:        # 通ったPodにだけリクエストを送る
            httpGet: { path: /readyz, port: 8080 }
          livenessProbe:         # 失敗が続いたら再起動する
            httpGet: { path: /healthz, port: 8080 }
            initialDelaySeconds: 10
          resources:
            requests: { cpu: 50m, memory: 64Mi }
            limits: { memory: 256Mi }
          lifecycle:
            preStop:
              sleep: { seconds: 5 }   # 振り分け先から外れるのを待つ
---
apiVersion: v1
kind: Service
metadata:
  name: api
spec:
  selector: { app: api }
  ports:
    - port: 8080
      targetPort: 8080
```

- 同じNamespace内からは、`http://api:8080` で接続できます。
- `livenessProbe` ではデータベースの状態を確認しないようにします。データベースの障害で、APIが再起動を繰り返すためです。
- `preStop` の `sleep` は、Kubernetes 1.30以降で標準で使えます（1.34で安定版）。
- イメージはレジストリに置きます。非公開の場合は、取得用の認証情報（`imagePullSecrets`）が必要です。

### Ingressとミドルウェア

```yaml
apiVersion: traefik.io/v1alpha1
kind: Middleware
metadata:
  name: ratelimit
spec:
  rateLimit:
    average: 20
    burst: 60
---
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: api
  annotations:
    cert-manager.io/cluster-issuer: letsencrypt
    traefik.ingress.kubernetes.io/router.middlewares: myapp-ratelimit@kubernetescrd
spec:
  ingressClassName: traefik
  tls:
    - hosts: [api.example.com]
      secretName: api-tls
  rules:
    - host: api.example.com
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: api
                port: { number: 8080 }
```

ミドルウェアの指定は `<Namespace>-<名前>@kubernetescrd` の形です。Namespaceを変えるときは、ここも直します。

新しく振り分けを設計するなら、後継の仕様である **Gateway API** も選択肢です。

レート制限などで利用者のIPアドレスが必要な場合は、注意が必要です。k3sの標準構成では、Traefikから送信元IPが見えないことがあります。Traefikの `externalTrafficPolicy` の設定や、CDNのヘッダーの扱いを確認してください。

## 手順4：秘密値とデータベース

### Secret

```bash
kubectl create secret generic api-secret -n myapp --from-env-file=./api.env
```

Secretの値はbase64で **符号化されているだけで、暗号化ではありません**。

- k3sの `--secrets-encryption` で、保存時の暗号化を有効にする
- Secretを読める利用者を絞る
- 秘密値を平文のままGitに入れない（管理したい場合はSOPSなどで暗号化する）

### PostgreSQL

データを持つアプリは、StatefulSetとPersistentVolumeClaimで動かします。k3s標準の `local-path` ストレージは **そのサーバーのディスク** です。サーバーが壊れるとデータも失われます。

| 方法 | 特徴 |
| --- | --- |
| クラスターの外のマネージドDBを使う | 運用の負担が小さい |
| StatefulSet（1台） | 構成が単純。バックアップと復元は自分で行う |
| CloudNativePGなどのOperator | レプリカやバックアップを扱えるが、学ぶことが増える |

## 手順5：通信を制限する（NetworkPolicy）

何も指定しないと、すべてのPod同士が通信できます。まず受信をすべて禁止し、必要な通信だけを許可します。

```yaml
# 1. このNamespaceへの受信をすべて禁止
apiVersion: networking.k8s.io/v1
kind: NetworkPolicy
metadata:
  name: default-deny
spec:
  podSelector: {}
  policyTypes: [Ingress]
---
# 2. APIは Traefik と Web からだけ受け付ける
apiVersion: networking.k8s.io/v1
kind: NetworkPolicy
metadata:
  name: allow-api
spec:
  podSelector:
    matchLabels: { app: api }
  ingress:
    - from:
        - namespaceSelector:
            matchLabels: { kubernetes.io/metadata.name: kube-system }
          podSelector:
            matchLabels: { app.kubernetes.io/name: traefik }
        - podSelector:
            matchLabels: { app: web }
      ports:
        - port: 8080
---
# 3. データベースは API とマイグレーションとバックアップからだけ
apiVersion: networking.k8s.io/v1
kind: NetworkPolicy
metadata:
  name: allow-postgres
spec:
  podSelector:
    matchLabels: { app: postgres }
  ingress:
    - from:
        - podSelector: { matchLabels: { app: api } }
        - podSelector: { matchLabels: { app: migrate } }
        - podSelector: { matchLabels: { app: backup } }
      ports:
        - port: 5432
```

WebにもTraefikからの受信を許可するポリシーが必要です。適用したら、**つながるべき通信と、つながってはいけない通信の両方** を試します。

## 手順6：デプロイと切り戻し

環境ごとの違いは、`kubectl` に組み込まれた **Kustomize** で管理します。Kustomizeの `namespace:` はリソースの配置先を指定するだけで、Namespace自体は作りません。

```text
k8s/
  base/                  # 共通の定義
    kustomization.yaml
    api.yaml
    web.yaml
    postgres.yaml
    network-policy.yaml
  overlays/
    production/          # ホスト名、Pod数、イメージのタグ
    staging/
```

```yaml
# overlays/production/kustomization.yaml
apiVersion: kustomize.config.k8s.io/v1beta1
kind: Kustomization
namespace: myapp
resources:
  - ../../base
images:
  - name: registry.example.com/myapp/api
    newTag: 1a2b3c4
```

データベースのマイグレーションは、**Job** として1回だけ実行します。

```yaml
apiVersion: batch/v1
kind: Job
metadata:
  name: migrate-1a2b3c4       # バージョンごとに別の名前にする
spec:
  backoffLimit: 0
  template:
    metadata:
      labels: { app: migrate }
    spec:
      restartPolicy: Never
      containers:
        - name: migrate
          image: registry.example.com/myapp/api:1a2b3c4
          args: ["migrate", "up"]
          envFrom:
            - secretRef: { name: api-secret }
```

このJobは `kustomization.yaml` の外で適用するため、`images` の指定は反映されません。Jobの名前とイメージのタグは、版ごとに書き換えます。

### 初回だけ：データベースを先に用意する

マイグレーションの前に、Namespace（手順3）とSecret（手順4）を作り、データベースを起動しておきます。`postgres.yaml` には、StatefulSetと `postgres` という名前のServiceを定義します。

```bash
kubectl apply -n myapp -f k8s/base/network-policy.yaml -f k8s/base/postgres.yaml
kubectl rollout status -n myapp statefulset/postgres --timeout=300s
```

初回は、このあと次の手順の2と3を実行します。

### 毎回の更新

```bash
#!/usr/bin/env bash
set -euo pipefail          # マイグレーションが失敗したら、反映せずに止める

# 1. バックアップを取る（この前に実行する）
# 2. マイグレーション
kubectl apply -n myapp -f migrate-job.yaml
kubectl wait -n myapp --for=condition=complete job/migrate-1a2b3c4 --timeout=300s

# 3. 反映する（事前に kubectl diff -k で差分を確認しておく）
kubectl apply -k k8s/overlays/production
kubectl rollout status -n myapp deployment/api --timeout=300s
```

問題があれば切り戻します。

```bash
kubectl rollout undo -n myapp deployment/api
```

- 更新中は新旧のPodが同時に動きます。**APIとデータベースは、旧版と互換** に保ちます。
- `rollout undo` で戻るのはPodの定義だけです。データベースは戻りません。戻したあとは、`kustomization.yaml` の `newTag` も戻した版に合わせます。そうしないと、次の `apply` で新しい版に戻ってしまいます。
- 無停止に近づけるには、probe、`preStop`、アプリの終了処理がそろっている必要があります。
- 更新中は一時的にPodが増えるため、その分のメモリーの余裕が必要です。

慣れてきたら、Gitの内容を自動で反映する **GitOps**（Argo CD、Fluxなど）も検討できます。

## 手順7：バックアップと監視

| 対象 | 方法 |
| --- | --- |
| データベース | CronJobで `pg_dump` を実行し、暗号化してクラスターの外へ保存する |
| クラスターの状態 | k3sのデータストアとサーバートークンをバックアップする |
| 定義ファイル | Gitで管理する |
| 秘密値 | 安全な場所に別に保管する |
| 監視 | 外形監視に加え、Podの再起動、ディスク、証明書の状態を確認する |

よく使う確認コマンドです。

```bash
kubectl get pods -n myapp
kubectl describe pod -n myapp <Pod名>      # 起動しない理由を調べる
kubectl logs -n myapp deployment/api
kubectl get certificate -n myapp           # 証明書の状態
kubectl get events -n myapp --sort-by=.lastTimestamp
```

「バックアップがある」だけでは不十分です。別の環境に **実際に復元できること** を確認します。

## 移行の進め方

1. 別のサーバー、または手元の環境でk3sを試す
2. 状態を持たないWeb・APIから移す
3. ステージング用のホスト名で、更新と切り戻しを練習する
4. データベースの移行手順と戻し手順を決める
5. 保守時間にデータを移し、DNSを切り替える
6. 確認が終わるまで、旧環境を残す（書き込みが二重にならないよう停止しておく）

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。契約前に公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| k3s、cert-manager | 0円 |
| サーバー | Kubernetesの部品自体がメモリーを使うため、同じアプリでもComposeより1段上のプランになりやすい。1台なら4GB以上（月1,800〜3,500円程度から） |
| 冗長化 | k3sの制御部分を冗長にするにはサーバーが3台以上必要。費用はほぼ3倍 |
| 移行期間 | 旧環境と新環境の二重払い |
| イメージのレジストリ | 非公開のイメージは、保存容量に応じて費用がかかることがある |
| 初期の手間 | 最大（設計、移行、練習） |

参考として、マネージドKubernetesでは、クラスター管理の料金がかかるサービスがあります（例：Amazon EKSは1クラスターあたり時間課金。サービスによって無料枠や無料の管理プランもある）。これにノードの費用が加わります。

費用より大きいのは **学習と運用の時間** です。導入の理由が明確な場合に選びます。

### モバイルアプリ・IoTで使う場合

- 利用者や機器が増えたときに、Podを増やして対応しやすくなります
- MQTTブローカーを複数台で動かす構成（EMQXなど）も載せられます
- ただし、小さなサービスには過剰です。L2・L3やBaaSで足りるかを先に検討します

## まとめ

| レベル | 構成 | 主な目的 |
| --- | --- | --- |
| L1 | Nginx + certbot | 基本の仕組みを理解する |
| L2 | Caddy | 複数アプリと証明書の自動化 |
| L3 | Traefik + Compose | アプリごとの公開設定と環境分離 |
| L4 | Kubernetes（k3s） | 宣言的な管理、ローリング更新、通信制限 |

Kubernetesは強力ですが、運用する部品も増えます。「何に困っていて、何を解決したいのか」を決めてから導入するのがおすすめです。小さな構成で足りているなら、そのまま使い続けるのも良い設計です。
