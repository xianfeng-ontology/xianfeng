<?php
/* mock webhook 接收器：收到 POST 追加到 webhook_recv.log（端到端测试用） */
$in = file_get_contents('php://input');
file_put_contents(__DIR__ . '/webhook_recv.log', $in . "\n", FILE_APPEND);
echo '{"errcode":0,"errmsg":"ok"}';
