---
title: EC2の自動開始・停止と国内カレンダーの運用を考える
description: AWSでEC2の稼働時間と国内カレンダーを扱うための構成を整理し、EventBridge Schedulerの停止失敗をCloudWatchやCloudTrailから調べた過程を紹介します。
pubDate: 2026-11-02
category: Technology
draft: false
---

業務で使うシステムが、夜間や休日も動き続けている。常時稼働が必要でなければ、使う時間に合わせてサーバーを開始・停止することで、運用の手間や費用を見直せます。

今回はAWS上のEC2で動くサービスについて、自動開始・停止と国内カレンダーの登録に取り組みました。その確認中に、予定時刻になっても停止処理が完了しない事象が発生しました。

この記事では、仕組みの考え方と、失敗をどのように切り分けたかを紹介します。具体的なアカウント番号やインスタンスIDは省いています。

## 時刻だけでなく、営業日も考える

平日の朝に起動し、夜に停止するだけなら、曜日と時刻を指定したスケジュールで実現できます。しかし、月曜日から金曜日の中にも祝日はあります。年末年始や会社独自の休業日も、暦どおりとは限りません。

そのため、**いつ処理を試みるか**と、**その日を営業日として扱うか**を分けて考えます。国内の祝日や休業日をカレンダーに登録し、開始時の判定に反映することで、不要な日に起動しない運用を目指します。一方、停止処理を休業日にも行うかどうかは、前日から起動したままのケースも考えて決める必要があります。

カレンダーは登録して終わりではありません。翌年の祝日、振替休日、臨時の休業日や営業日の変更を、定期的に確認する運用が必要です。

例えば、月曜日が祝日の週も、曜日指定のタイマーは月曜の朝に動きます。AWS Systems ManagerのChange Calendarを使う設計なら、起動手順の先頭でカレンダーの状態を読み、営業中（`OPEN`）のときだけ次の起動ステップへ進めます。こうすれば、振替休日が増えたときの変更箇所はカレンダーです。確認するときは、祝日の朝に「時刻どおりに手順が始まったか」と「起動を見送ったか」の両方を見ます。

## スケジュールからEC2までの流れ

今回確認した停止処理は、EventBridge SchedulerからEC2を直接呼ぶのではなく、Systems Manager Automationを経由する構成でした。

```text
EventBridge Scheduler（予定時刻）
    │ Automationの実行を依頼
    ▼
Systems Manager Automation（手順を実行）
    │ 対象インスタンスの停止を依頼
    ▼
EC2（停止処理）
```

SchedulerとAutomationは、それぞれIAMロールを使います。前者はAutomationを開始するため、後者はEC2を操作するための権限を持ちます。実行対象や権限の範囲を確認し、必要な操作に絞ることが大切です。

## 20時になっても停止できない

停止予定時刻の20時に、CloudWatchで次の3つの指標がそれぞれ「1」になっていました。

| 指標 | 読み取れること |
| --- | --- |
| `InvocationAttemptCount` | ターゲットの呼び出しが試行された |
| `TargetErrorCount` | ターゲットAPIが例外を返した |
| `InvocationDroppedCount` | 再試行ポリシーの上限に達し、呼び出しの試行を終了した |

スケジュールが動いたことと、EC2が停止したことは別です。この指標からは呼び出しが失敗したことが分かりますが、**何が原因だったか、EC2が最終的にどの状態かまでは分かりません**。まずEC2コンソールで実際の状態を確認し、必要であれば運用手順に従って停止します。

## CloudTrailで追跡し、経路を見直す

次にCloudTrailで、対象のリージョンと時刻を確認して `StopInstances` を検索しました。該当時刻の記録は見つかりませんでしたが、過去には別の時刻にAutomationや手動操作による停止の記録がありました。

ここで重要だったのは、**検索したAPIが処理のどの段階にあるか**です。今回のスケジュールのターゲットは、EC2の `StopInstances` ではなく、Automationの `StartAutomationExecution` でした。Automationが開始されなければ、その先のEC2停止まで進みません。

CloudTrailに目的のイベントがないことだけで、原因や呼び出しの有無を断定することはできません。リージョン、時間帯、検索条件を確認し、Schedulerのターゲット、Automationの実行履歴、必要に応じて関連するAPIの記録を合わせて調べます。

同じ20時の記録でも、どこまで到達したかによって次に見る場所が変わります。

| 20時の実行で見つかった記録 | 次に確かめること |
| --- | --- |
| Schedulerにエラーがあり、Automationの実行IDを見つけられない | Schedulerが渡した手順名・入力と、失敗メッセージを照合する |
| Automationの実行IDがある | その実行を開き、どのステップまで進んだかを確認する |
| EC2が停止要求を受け付けた | 対象インスタンスが停止処理中（`stopping`）から停止済み（`stopped`）に移ったかを確認する |

また、20時の集計にある「破棄1件」は、Schedulerがその呼び出しを打ち切った件数です。その値だけから、何回再試行したかは読み取れません。

## ロール、入力、失敗メッセージを確認する

確認したスケジュールには、Automationドキュメント、対象インスタンス、Automation用ロールが指定されていました。Scheduler用ロールについては、次の点を順に確認しました。

- `ssm:StartAutomationExecution` の許可と、対象ドキュメントの範囲
- Automation用ロールを渡すための `iam:PassRole` とその条件
- Schedulerがロールを引き受けるための信頼関係
- ドキュメント名と、渡すパラメータ名・形式の一致

今回共有された調査内容では、権限ポリシーと信頼関係に明らかな誤りは見つかっていません。**根本原因と修正後の再実行結果は、まだ確認できていません。**

次の手がかりは、失敗した呼び出しを保存するデッドレターキュー（DLQ）です。設定されていれば、SQSに届いたメッセージの `ERROR_CODE` や `ERROR_MESSAGE` を確認できます。メッセージがない場合も、それだけで原因は決められません。キューへの送信権限、設定、保持期間などを確認します。

また、確認したスケジュールには対象インスタンスが1台だけ指定されていました。複数台を自動停止したい場合は、別のスケジュールも含めて、どのインスタンスがどの処理の対象なのか確認が必要です。

## まとめ

- 曜日・時刻に加え、祝日や独自の休業日をどう扱うか決める。
- Schedulerの成功だけでなく、Automationの結果とEC2の実際の状態まで確認する。
- 失敗時は、ターゲットの種類を確かめ、CloudWatch、CloudTrail、Automation履歴、DLQをつないで調べる。
- カレンダーの更新と、自動化が意図どおり動いているかの監視を運用に組み込む。

自動化の目的は、設定を一度作って安心することではありません。失敗したときに気づき、原因を追いかけ、必要な操作に戻れることも、運用の大切な部分です。

参考: [EventBridge SchedulerのCloudWatch指標](https://docs.aws.amazon.com/scheduler/latest/UserGuide/monitoring-cloudwatch.html)、[Schedulerのトラブルシューティング](https://docs.aws.amazon.com/scheduler/latest/UserGuide/troubleshooting.html)、[Systems Manager Change Calendar](https://docs.aws.amazon.com/systems-manager/latest/userguide/systems-manager-change-calendar.html)

## 設定例：日本の休日を起動手順に反映する

1. **休業日を登録する。** Systems ManagerのChange Calendarで、通常は実行を許可する `DEFAULT_OPEN` のカレンダーを作ります。日本の祝日や会社の休業日を予定として登録すると、その期間は `CLOSED` になります。まとめて登録する場合は、対応するカレンダーアプリから休日の予定をiCalendar形式（`.ics`）で書き出し、取り込み時にタイムゾーンを確認します。[AWSのカレンダー取り込み手順](https://docs.aws.amazon.com/systems-manager/latest/userguide/change-calendar-import.html)
2. **起動の時刻と手順を結び付ける。** EventBridge Schedulerに平日朝の時刻と `Asia/Tokyo` を指定し、ターゲットにSystems Managerの `StartAutomationExecution` を設定します。呼び出された起動用の手順書（ランブック）がカレンダーを参照し、許可された日にEC2を起動する構成です。カレンダーをどの操作に適用するかは、この手順書で決まります。[Automationとカレンダーの連携](https://docs.aws.amazon.com/systems-manager/latest/userguide/systems-manager-change-calendar-automations.html)
3. **時刻を指定して判定を試す。** `GetCalendarState` で「祝日の月曜朝」と「翌営業日の同時刻」を問い合わせます。前者が `CLOSED`、後者が `OPEN` なら、インスタンスを動かす前に、起動判断に使う日付と時刻を検証できます。[AWSのカレンダー状態の確認](https://docs.aws.amazon.com/systems-manager/latest/userguide/systems-manager-change-calendar-working.html)
