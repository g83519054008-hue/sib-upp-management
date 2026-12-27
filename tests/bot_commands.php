<?php
declare(strict_types=1);

// Isolated Bitrix callback fixtures: no real portal, worker, AI API or OData.
namespace Sib\Management {
    final class Config
    {
        public const MODULE='ooosib.management', CODE='upp_management', CONTEXT_TTL=900;
        public static array $cfg=['enabled'=>true,'allowed_users'=>[7]];
        public static function load():array { return self::$cfg; }
        public static function allowed(array $cfg,int $user):bool {
            return $user>0 && ($cfg['enabled']??false)===true && in_array($user,$cfg['allowed_users'],true);
        }
    }
    final class Queue
    {
        public static array $jobs=[];
        public function enqueue(int $id,int $user,int $bot):void { self::$jobs[]=[$id,$user,$bot]; }
    }
    final class Journal {}
}
namespace Bitrix\Main\Config {
    final class Option { public static function get(string $module,string $key,string $default):string { return '99'; } }
}
namespace Bitrix\Im\V2\Chat {
    final class PrivateChat {
        public function __construct(private int $author,private int $bot) {}
        public function getCompanionId(int $user):int { return $user===$this->author?$this->bot:$this->author; }
    }
}
namespace Bitrix\Im\V2 {
    final class AccessResult {
        public function __construct(private bool $ok) {}
        public function isSuccess():bool { return $this->ok; }
    }
    final class Message {
        public static array $records=[];
        private array $row;
        public function __construct(private int $id) { $this->row=self::$records[$id]??[]; }
        public function getId():int { return $this->row?$this->id:0; }
        public function getAuthorId():int { return $this->row['author']??0; }
        public function isSystem():bool { return $this->row['system']??false; }
        public function checkAccess(int $user):AccessResult { return new AccessResult($this->row['access']??true); }
        public function getChat():object { return $this->row['chat']; }
        public function getMessage():string { return $this->row['text']; }
    }
}
namespace Bitrix\Im {
    final class Bot {
        public static array $sent=[];
        public static array $registration=['MODULE_ID'=>'ooosib.management','CODE'=>'upp_management'];
        public static function getCache(int $id):array { return self::$registration; }
        public static function addMessage(array $bot,array $message):int { self::$sent[]=[$bot,$message]; return 123; }
    }
}
namespace {
    use Sib\Management\{Bot,Config,Diagnostics,Journal,Queue};
    use Bitrix\Im\Bot as ImStub;
    use Bitrix\Im\V2\Message;
    use Bitrix\Im\V2\Chat\PrivateChat;
    define('IM_MESSAGE_PRIVATE','P');
    final class CUser {
        public static array $users=[7=>['ACTIVE'=>'Y'],8=>['ACTIVE'=>'Y'],9=>['ACTIVE'=>'N'],10=>['ACTIVE'=>'Y','EXTERNAL_AUTH_ID'=>'bot']];
        public static function GetByID(int $id):self { return new self($id); }
        private function __construct(private int $id) {}
        public function Fetch():array|false { return self::$users[$this->id]??false; }
    }
    require __DIR__.'/../module/ooosib.management/lib/Diagnostics.php';
    require __DIR__.'/../module/ooosib.management/lib/Bot.php';
    function verifyBot(bool $ok,string $label):void { if (!$ok) throw new RuntimeException('FAIL '.$label); echo 'PASS '.$label."\n"; }
    function receive(int $id,int $user,string $text,array $overrides=[],array $record=[]):void {
        Message::$records[$id]=$record+['author'=>$user,'chat'=>new PrivateChat($user,99),'text'=>$text];
        verifyBot(Bot::onMessageAdd($id,$overrides+['BOT_ID'=>99,'FROM_USER_ID'=>$user,'TO_USER_ID'=>99,
            'DIALOG_ID'=>(string)$user,'MESSAGE_TYPE'=>IM_MESSAGE_PRIVATE,'MESSAGE'=>$text])===true,'Callback returns normally');
    }
    $checks=['ai'=>static fn()=>throw new RuntimeException('Help must not check external systems')];
    $help=Diagnostics::answer('help',false,$checks,new Journal());
    foreach (['/help','/status','/reset','всё доступное время','по годам','все доступные организации','на сегодня','заменяют старые','исходящие платежи','не прибыль','Пример диалога','Выгрузи в Excel','Переписка останется'] as $s) {
        verifyBot(str_contains($help['text'],$s),'Help contains '.$s);
    }
    verifyBot($help['attachment']===null&&!str_contains($help['text'],'/check')&&!isset($help['bytes']),'Ordinary help has no privileged diagnostics or file');
    verifyBot(str_contains($help['text'],'Автоматический сброс')&&substr_count($help['text'],'15 мин.')===2,'Default context and clarification timeouts are shown');
    $customHelp=Diagnostics::answer('help',false,$checks,new Journal(),['report'=>1200,'clarification'=>75]);
    verifyBot(str_contains($customHelp['text'],'через 20 мин.')&&str_contains($customHelp['text'],'1 мин. 15 сек.')&&!str_contains($customHelp['text'],'15 мин.'),'Help uses configured timeouts independently');
    verifyBot(str_contains(Diagnostics::answer('unknown',false,$checks,new Journal(),['report'=>30,'clarification'=>45])['text'],'через 30 сек.'),'Unknown command help uses live configuration too');
    verifyBot(str_contains(Diagnostics::answer('help',true,$checks,new Journal())['text'],'/check'),'Administrator help explains check');
    verifyBot(str_contains(Diagnostics::answer('unknown',false,$checks,new Journal())['text'],'Команда не распознана.'),'Unknown command leads to help');
    foreach (['help','/help','помощь','/помощь','справка','/справка','Помощь!'] as $alias) verifyBot(Diagnostics::command($alias)==='help','Alias '.$alias);

    receive(1,8,'Покажи продажи');
    verifyBot(count(ImStub::$sent)===1&&Queue::$jobs===[],'Unlisted active human receives one local denial, no queue');
    [$bot,$message]=ImStub::$sent[0];
    verifyBot($bot===['BOT_ID'=>99,'MODULE_ID'=>'ooosib.management']&&$message['DIALOG_ID']==='8'
        &&$message['MESSAGE']==='У вас нет доступа к управленческому помощнику. Для получения доступа обратитесь в обслуживающую организацию.','Denial is addressed to the real sender and contains only fixed text');
    receive(2,8,'/help'); receive(3,8,'/check');
    verifyBot(count(ImStub::$sent)===3&&Queue::$jobs===[],'Unauthorized commands never run help, checks or tools');
    receive(4,7,'помощь'); receive(5,7,'Покажи продажи');
    verifyBot(Queue::$jobs===[[4,7,99],[5,7,99]]&&count(ImStub::$sent)===3,'Authorized requests follow unchanged worker path');
    receive(6,9,'Покажи продажи'); receive(7,10,'Покажи продажи'); receive(8,99,'Покажи продажи');
    receive(9,8,'Покажи продажи',['MESSAGE_TYPE'=>'C']); receive(10,8,'Покажи продажи',['SYSTEM'=>'Y']);
    receive(11,8,'Покажи продажи',['DIALOG_ID'=>'7']); receive(12,8,'Покажи продажи',['TO_USER_ID'=>500]);
    receive(13,8,'Покажи продажи',[],['author'=>7]); receive(14,8,'Покажи продажи',[],['chat'=>new PrivateChat(8,123)]);
    receive(15,8,'Покажи продажи',[],['access'=>false]); receive(16,8,''); receive(17,0,'Покажи продажи');
    verifyBot(count(ImStub::$sent)===3&&count(Queue::$jobs)===2,'Bots, inactive users, groups, invalid or forged messages do not receive a reply or enqueue');
    Config::$cfg['enabled']=false;
    receive(18,7,'Покажи продажи');
    verifyBot(count(Queue::$jobs)===2&&count(ImStub::$sent)===3,'Disabled module remains disabled for allowed users');
    Config::$cfg['diagnostics_enabled']=true;
    receive(19,7,'статус');
    verifyBot(Queue::$jobs[2]===[19,7,99],'Allowed maintenance diagnostics remain available when configured');
    try { Bot::message(['id'=>1,'user'=>8,'bot'=>99],Config::$cfg); throw new RuntimeException('Unauthorized worker access'); }
    catch (DomainException) { verifyBot(true,'Worker still rejects unlisted users'); }
}
