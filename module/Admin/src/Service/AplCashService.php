<?php

/*
 * To change this license header, choose License Headers in Project Properties.
 * To change this template file, choose Tools | Templates
 * and open the template in the editor.
 */

namespace Admin\Service;

use Laminas\Http\Client;
use Laminas\Json\Decoder;
use Laminas\Json\Encoder;
use Company\Entity\Office;
use Application\Entity\Supplier;
use Company\Entity\Legal;
use Company\Entity\Contract;
use Application\Entity\Order;
use Application\Entity\Client as AplClient;
use User\Entity\User;
use Company\Entity\Cost;
use Laminas\Validator\Date;
use Cash\Entity\Cash;
use Cash\Entity\CashDoc;
use Stock\Entity\Mark;
use DateTime;
use DateInterval;
use DatePeriod;


/**
 * Description of AplCashService
 *
 * @author Daddy
 */
class AplCashService {

    /**
     * Doctrine entity manager.
     * @var \Doctrine\ORM\EntityManager
     */
    private $entityManager;

    /**
     * Admin manager
     * @var \Admin\Service\AdminManager
     */
    private $adminManager;

    /**
     * Legal manager.
     * @var \Company\Service\LegalManager
     */
    private $legalManager;  
        
    /**
     * Cash manager.
     * @var \Cash\Service\CashManager
     */
    private $cashManager;  
    
    /**
     * Mark manager.
     * @var \Stock\Service\MarkManager
     */
    private $markManager;  
    
    public function __construct($entityManager, $adminManager,  
            $legalManager, $cashManager, $markManager)
    {
        $this->entityManager = $entityManager;
        $this->adminManager = $adminManager;
        $this->legalManager = $legalManager;
        $this->cashManager = $cashManager;
        $this->markManager = $markManager;
    }
    
    protected function aplApi()
    {
        return 'https://old.autopartslist.ru/api/';
        
    }
    
    protected function aplApiKey()
    {
        $settings = $this->adminManager->getAplExchangeSettings();
        return md5(date('Y-m-d').'#'.$settings['apl_secret_key']);
    }
    
    /**
     * Получить офис по коду АПЛ
     * 
     * @param integer $officeAplId
     * @return Office
     */
    public function officeFromAplId($officeAplId)
    {
        $office = $this->entityManager->getRepository(Office::class)
                ->findOneBy(['aplId' => $officeAplId]);
        return $office;        
    }
    
    /**
     * Получить организацию поставщика по коду АПЛ
     * 
     * @param integer $supplierAplId
     * @param date $dateStart
     * @param array $legalInfo
     * @return Legal
     */
    private function legalFromSupplierAplId($supplierAplId, $dateStart = null, $legalInfo = null)
    {
        $supplier = $this->entityManager->getRepository(Supplier::class)
                ->findOneBy(['aplId' => $supplierAplId]);
        
        if ($supplier){
            $legal = $this->entityManager->getRepository(Supplier::class)
                    ->findDefaultSupplierLegal($supplier, $dateStart);
            
            if (!$legal){
                $legal = $this->legalManager->addLegal($supplier->getLegalContact(), [
                    'name' => $supplier->getName(),
                    'inn' => '',
                    'kpp' => '',
                    'ogrn' => '',
                    'okpo' => '',
                    'head' => '',
                    'chiefAccount' => '',
                    'info' => '',
                    'address' => '',
                    'status' => Legal::STATUS_ACTIVE,
                    'dateStart' => $dateStart,
                ]);
            }
            
            return $legal;
        }   
        
        if ($legalInfo){
            if (isset($legalInfo['inn'])){
                $legal = $this->entityManager->getRepository(Legal::class)
                        ->findOneBy(['inn' => $legalInfo['inn'], 'kpp' => $legalInfo['kpp']]);
                if ($legal){
                    return $legal; 
                }
            }    
        }    
        
        throw new \Exception("Не удалось найти поставщика ($supplierAplId) и организацию ($inn/$kpp)");
           
        return;        
    }
    
    /**
     * Получить контракт по умолчанию
     * 
     * @param Office $office
     * @param Legal $legal
     * @param date $dateStart
     * @param string $act
     * @param integer $pay
     * 
     * @return Contract
     */
    private function findDefaultContract($office, $legal, $dateStart, $act, $pay = Contract::PAY_CASH)
    {
        $dateValidator = new Date();
        $dateValidator->setFormat('Y-m-d H:i:s');
        if (!$dateValidator->isValid($dateStart)){
            $dateStart = '2012-05-15';
        }
        
        $contract = $this->entityManager->getRepository(Office::class)
                ->findDefaultContract($office, $legal, $dateStart, $pay);
        
        if (!$contract){
            $contract = $this->legalManager->addContract($legal, 
                    [
                        'office' => $office->getId(),
                        'name' => ($pay == Contract::PAY_CASH) ? 'Поставка Н':'Поставка БН',
                        'act' => trim($act),
                        'dateStart' => $dateStart,
                        'status' => Contract::STATUS_ACTIVE,
                        'kind' => Contract::KIND_SUPPLIER,
                        'pay' => $pay,
                        'nds' => Contract::NDS_NO,
                    ]);
        }
        
        return $contract;
    }
                
    /**
     * Получить статус оплаты договора
     * 
     * @param array $data
     * @return integer
     */
    private function getCashContract($data)
    {
        $cashless = Contract::PAY_CASH;
        if (isset($data['cashless'])){
            if ($data['cashless'] == 1){
                $cashless = Contract::PAY_CASHLESS;
            }
        }
        
        return $cashless;
    }
    
    /**
     * Получить статус платежа
     * 
     * @param array $data
     * @return integer
     */
    private function getPaymentStatus($data)
    {
        $paymentStatus = CashDoc::STATUS_ACTIVE;
        if ($data['publish'] == 0 || $data['sort'] == 0){
            $paymentStatus = CashDoc::STATUS_RETIRED;            
        }
        return $paymentStatus;
    }

    /**
     * Получить статус чека
     * 
     * @param array $data
     * @return integer
     */
    private function getCheckStatus($data)
    {
        $checkStatus = CashDoc::CHECK_RETIRED;
        if ($data['check'] == 1){
            $checkStatus = CashDoc::CHECK_ACTIVE;            
        }
        
        return $checkStatus;
    }

    /**
     * Получить операцию платежа
     * 
     * @param array $data
     * @return integer
     */
    private function getPaymentKind($data)
    {
        $kind = (empty($data['kind'])) ? '':$data['kind'];
        switch($kind){
            case 'in1': return CashDoc::KIND_IN_PAYMENT_CLIENT;
            case 'in2': return CashDoc::KIND_IN_RETURN_USER;
            case 'in3': return CashDoc::KIND_IN_REFILL;
            case 'in6': return CashDoc::KIND_IN_REFILL;
            case 'in4': return CashDoc::KIND_IN_RETURN_SUPPLIER;
            case 'out1': return CashDoc::KIND_OUT_USER;
            case 'out2': return CashDoc::KIND_OUT_SUPPLIER;
            case 'out8': return CashDoc::KIND_OUT_COURIER;
            case 'out3': return CashDoc::KIND_OUT_REFILL;
            case 'out7': return CashDoc::KIND_OUT_REFILL;
            case 'out4': return CashDoc::KIND_OUT_RETURN_CLIENT;
            case 'out5': return CashDoc::KIND_OUT_COST;
            case 'out6': return CashDoc::KIND_OUT_SALARY;
            default:
                if ($data['sort'] >= 0 && $data['comment'] == 'Orders'){
                    return CashDoc::KIND_IN_PAYMENT_CLIENT;
                }
        }
        return;
    }

    /**
     * Загрузить платеж 
     * 
     * @param array $data
     */
    public function updatePayment($data)
    {
//        var_dump($data); exit;
        $docDate = (!empty($data['ds'])) ? $data['ds']:'';
        $dateValidator = new Date();
        $dateValidator->setFormat('Y-m-d H:i:s');
        if (!$dateValidator->isValid($docDate)){
            $docDate = $data['created'];
        }
        
        $dataCash = [
            'aplId' => $data['id'],
            'amount' => abs($data['sort']),
            //'status_ex' => Ptu::STATUS_EX_APL,
            'status' => $this->getPaymentStatus($data),
            'checkStatus' => $this->getCheckStatus($data),
            'dateOper' => $docDate,
            'kind' => $this->getPaymentKind($data),
            'comment' => (empty($data['info'])) ? null:$data['info'],
            'statusEx' => CashDoc::STATUS_EX_RECD,
        ];
        if (empty($dataCash['kind']) && empty($dataCash['amount'])){
            return true; // пустая запись
        }
        
        $cash = $this->entityManager->getRepository(Cash::class)
                ->findOneByAplId($data['sf']);
        if ($cash){
            $dataCash['cash'] = $cash->getId();
        }    
        if ($data['bo']){
            $user = $this->entityManager->getRepository(User::class)
                    ->findOneByAplId($data['sf']);
            if ($user){
                $dataCash['user'] = $user->getId();
            }    
        }    
        if ($data['type'] == 'Suppliers'){
            $supplier = $this->entityManager->getRepository(Supplier::class)
                    ->findOneByAplId($data['parent']);
            if ($supplier){
                $dataCash['supplier'] = $supplier->getId();
            }    
        }    
        if ($data['type'] == 'Tills'){
            $cashRefill = $this->entityManager->getRepository(Cash::class)
                    ->findOneByAplId($data['parent']);
            if ($cashRefill){
                $dataCash['cashRefill'] = $cashRefill->getId();
            }    
        }    
        if ($data['type'] == 'Users' || $data['type'] == 'Staffs'){
            $userRefill = $this->entityManager->getRepository(User::class)
                    ->findOneByAplId($data['parent']);
            if ($userRefill){
                $dataCash['userRefill'] = $userRefill->getId();
            } else {
                $dataCash['userRefill'] = (empty($dataCash['user'])) ? null:$dataCash['user'];
            }   
        }    
        if ($data['type'] == 'Costs'){
            $cost = $this->entityManager->getRepository(Cost::class)
                    ->findOneByAplId($data['parent']);
            if ($cost){
                $dataCash['cost'] = $cost->getId();
            }    
        }    
        if ($data['type'] == 'Offices'){
            $officeRefill = $this->entityManager->getRepository(Office::class)
                    ->findOneByAplId($data['parent']);
            if ($officeRefill){
                $cashRefill = $this->entityManager->getRepository(Cash::class)
                        ->defaultCash($officeRefill);
                $dataCash['cashRefill'] = $cashRefill->getId();
            }    
        }    
        if ($data['comment'] == 'Orders'){
            $order = $this->entityManager->getRepository(Order::class)
                    ->findOneByAplId($data['name']);
            if ($order){
                $dataCash['order'] = $order->getId();
                $dataCash['contact'] = $order->getContact()->getId();
                if ($order->getLegal()){
                    $dataCash['legal'] = $order->getLegal()->getId();                    
                }
            } else {
                $client = $this->entityManager->getRepository(AplClient::class)
                        ->findOneByAplId($data['parent']);
                if ($client){
                    $contacts = $client->getContacts();
                    $dataCash['contact'] = $contacts[0]->getId();
                } else {
                    throw new \Exception('Оплата не загружена! заказ: '.$data['name'].' клиент: '.$data['parent']);
//                    return false;
                }                   
            }   
        }    
        if ($data['comment'] == 'Payments'){
            $client = $this->entityManager->getRepository(AplClient::class)
                    ->findOneByAplId($data['parent']);
            if ($client){
                $contacts = $client->getContacts();
                $dataCash['contact'] = $contacts[0]->getId();
            }    
        }    
        $office = $this->officeFromAplId($data['off']);
        if ($office){
            $company = $this->entityManager->getRepository(Office::class)
                    ->findDefaultCompany($office, $docDate);
            $dataCash['company'] = $company->getId();
        }    
        
        $cashDoc = $this->entityManager->getRepository(CashDoc::class)
                ->findOneByAplId($data['id']);
        if ($cashDoc){
            $dataCash['contract'] = $cashDoc->getContract();
            $this->cashManager->updateCashDoc($cashDoc, $dataCash);
        } else {        
            if (!empty($dataCash['kind'])){
                $cashDoc = $this->cashManager->addCashDoc($dataCash);
            }    
        }    
                
        if ($cashDoc){
            return true;            
        }
                
        return false;
    }
        
    /**
     * Обновить статус загруженного платежа
     * @param integer $aplPaymentId
     * @return boolean
     */
    public function unloadedPayment($aplPaymentId)
    {
        $result = true;
        if (is_numeric($aplPaymentId)){
            $url = $this->aplApi().'aa-payment?api='.$this->aplApiKey();

            $post = [
                'paymentId' => $aplPaymentId,
            ];
            
            $client = new Client();
            $client->setUri($url);
            $client->setMethod('POST');
            $client->setParameterPost($post);

            $result = $ok = FALSE;
            try{
                $response = $client->send();
//                var_dump($response->getBody()); exit;
                if ($response->isOk()) {
                    $result = $ok = TRUE;
                }
            } catch (\Laminas\Http\Client\Adapter\Exception\RuntimeException $e){
                $ok = true;
            } catch (\Laminas\Http\Client\Adapter\Exception\TimeoutException $e){
                $ok = true;
            }    
            
            if ($ok){
            }

            unset($post);
        }    
        return $result;        
    }
    
    /**
     * Снять метку чек пробит в апл
     * @param CashDoc $cashDoc
     * @return boolean
     */
    public function uncheckPaymentCheck($cashDoc)
    {
        $result = true;
        if ($cashDoc){
//            $url = $this->aplApi().'uncheck-payment-check?api='.$this->aplApiKey();
            $url = $this->aplApi().'un-check?api='.$this->aplApiKey().'&paymentId='.$cashDoc->getAplId();

//            $post = [
//                'paymentId' => $cashDoc->getAplId(),
//            ];
            
//          return $url; //exit;
            
            $client = new Client();
            $client->setUri($url);
            $client->setMethod('GET');
//            $client->setParameterPost($post);

            $result = $ok = FALSE;
            try{
                $response = $client->send();
                
                return $response->getBody();
              
                if ($response->isOk()) {
                    $result = $ok = TRUE;
                    
                    $this->entityManager->getConnection()->update('cash_doc', ['check_status' => CashDoc::CHECK_RETIRED], ['id' => $cashDoc->getId()]);
                            
                } else {
                    return $response->getBody();
                }
            } catch (\Laminas\Http\Client\Adapter\Exception\RuntimeException $e){
                $ok = true;
                return $e->getMessage();
            } catch (\Laminas\Http\Client\Adapter\Exception\TimeoutException $e){
                $ok = true;
                return $e->getMessage();
            }    
            
            if ($ok){
            }

            unset($post);
        }    
        return $result;        
    }
    
    /**
     * Загрузить платеж из Апл
     * @param int $start
     * @param bool $debug
     * @return 
     */
    public function unloadPayment($start = 0, $debug = false)
    {
        $url = $this->aplApi().'unload-payment?api='.$this->aplApiKey();
        
        $post = [
            'start' => $start,
        ];

        $client = new Client();
        $client->setUri($url);
        $client->setMethod('POST');
        $client->setOptions(['timeout' => 60]);
        $client->setParameterPost($post);

        $response = $client->send();
        $body = $response->getBody();

//        var_dump($body); exit;
        try{
            $result = json_decode($body, true);
        } catch (\Laminas\Json\Exception\RuntimeException $ex) {
            var_dump($ex->getMessage());
            var_dump($body);
            exit;
        }
//        var_dump($result); exit;
        
        if ($debug){
            var_dump($result);
        }

        if (is_array($result)){
            if ($this->updatePayment($result)){ 
                $this->unloadedPayment($result['id']);
            }    
        } else {
            return false;
        }
        return true;
    }

    /**
     * Отправить платеж
     * @param CashDoc $cashDoc
     * @param bool $debug
     * 
     */
    public function sendPayment($cashDoc = null, $debug = false)
    {
        $url = $this->aplApi().'update-payment?api='.$this->aplApiKey();

        $result = false;

        if (empty($cashDoc)){
            $cashDoc = $this->entityManager->getRepository(CashDoc::class)
                    ->findForUpdateApl($cashDoc);
        }    
        
        if ($cashDoc){
//            $this->entityManager->refresh($cashDoc);
            $desc = [
                'kind' => $cashDoc->getKindAsApl(),
                'ds' => $cashDoc->getDateOper(),
                'info' => $cashDoc->getComment(),
                'comment' => $cashDoc->getInfo(),
                'parentparent' => $cashDoc->getAplParentParent(),
            ];

            $post = [
                'parent' => $cashDoc->getAplParent(),
                'type' =>   $cashDoc->getAplType(),
                'sort' =>   $cashDoc->getKindAmount(),
                'publish' => $cashDoc->getStatusAsApl(),
                'name' =>   ($cashDoc->getOrder()) ? $cashDoc->getOrder()->getAplId():0,
                'comment' => ($cashDoc->getOrder()) ? 'Orders':'',
                'desc' =>   Encoder::encode($desc),
                'user' =>   ($cashDoc->getUserCreator()) ? $cashDoc->getUserCreator()->getAplId():0,
                'sf' =>     $cashDoc->getAplSf(),
                'bo' =>     $cashDoc->getAplBo(),
                'link' =>   0,
                'check' =>  $cashDoc->getCheckStatusAsApl(),
                'created' => $cashDoc->getDateOper(),
                'aa' =>     1
            ];

            if ($cashDoc->getAplId()){
                $post['id'] = $cashDoc->getAplId();
            }
            
//            var_dump($post); exit;
            
            $client = new Client();
            $client->setUri($url);
            $client->setMethod('POST');
            $client->setOptions(['timeout' => 60]);
            $client->setParameterPost($post);            

            $ok = $result = false;
            try{
                $response = $client->send();
//                var_dump($response->getBody()); exit;
                if ($response->isOk()) {                    
                    $aplId = (int) $response->getBody();
                    if ($aplId){
                        $ok = $result = true;
                    }
                }
            } catch (\Laminas\Http\Client\Adapter\Exception\TimeoutException $e){
                $ok = true;
            }    

            if ($ok) {            
                $cashDoc->setStatusEx(CashDoc::STATUS_EX_APL);
                if (!$cashDoc->getAplId()){
                    $cashDoc->setAplId($aplId);
                }    
                $this->entityManager->persist($cashDoc);
                $this->entityManager->flush($cashDoc);
            }
            
            if ($debug){
                var_dump($post, $response->getBody());
            }

            $this->entityManager->detach($cashDoc);
        }
        
        return $result;
    }
    
    
    /**
     * Загрузка платежей
     * 
     * @return
     */
    public function unloadPayments()
    {
        ini_set('memory_limit', '512M');
        set_time_limit(900);
        $startTime = time();
        $start = 0;
        while (true){
            if ($this->unloadPayment($start)) {
                usleep(100);
                if (time() > $startTime + 840){
                    break;
                }
            } else {
                break;
            }    
           // $start++;
        }    
        while (true){
            if ($this->sendPayment()) {
                usleep(100);
                if (time() > $startTime + 840){
                    break;
                }
            } else {
                break;
            }    
           // $start++;
        }    
        return;
    }    
    
    /**
     * Проверка кассового чека
     */
    public function processChecks(int $daysBack = 30)
    {
        $settings = $this->adminManager->getAplExchangeSettings();
        
        $conn = ftp_connect($settings['till_ftp']);
        if (!$conn || !ftp_login($conn, $settings['till_ftp_login'], $settings['till_ftp_passw'])) {
            //throw new \Exception("Не удалось подключиться к FTP кассы Перово");
            return;
        }
        
        ftp_pasv($conn, true); // Включаем пассивный режим

        $endDate = new DateTime();
        $beginDate = new DateTime();
        $beginDate->setDate(2026, 4, 1);
        $startDate = (new DateTime())->sub(new DateInterval("P{$daysBack}D"));
        $period = new DatePeriod($startDate, new DateInterval('P1D'), $endDate, DatePeriod::INCLUDE_END_DATE);

        $results = [];

        foreach ($period as $date) {
            
            if ($date < $beginDate){
                continue;
            }
            
            $dateFolder = $date->format('Y_m_d');
            
            $remoteDir = "/ErrorCheck/{$dateFolder}/";

            // Пробуем зайти в папку
            if (@ftp_chdir($conn, $remoteDir)) {
                $files = ftp_nlist($conn, ".");
                
                if ($files) {
                    foreach ($files as $filename) {
                        // Регулярка для извлечения ID из формата check435102_133434.txt
                        if (preg_match('/^check(\d+)_/', $filename, $matches)) {
                            $checkId = $matches[1];
                            
                            // 1. Здесь выполняете логику обновления БД (Laminas\Db\Sql или Doctrine)
                            $cashDoc = $this->entityManager->getRepository(CashDoc::class)
                                    ->findOneBy(['aplId' => $checkId]);
                            if (!$cashDoc){
                                //throw new \Exception("Не найден документ aplId: $checkId");
                                continue;
                            }
                             $this->cashManager->updateCashDocCheckStatus($cashDoc, CashDoc::CHECK_FALL);
                            
                            // 2. Переименовываем файл, чтобы не обрабатывать повторно
                            $newName = "processed_" . $filename;
                            if (ftp_rename($conn, $filename, $newName)) {
                                $results[] = "ID {$checkId}: обработан и переименован.";
                            }
                        }
                    }
                }
                ftp_chdir($conn, "/"); // Возвращаемся в корень
            }
        }

        ftp_close($conn);
        return $results;
    }
    
    /**
     * Загрузить маркировку из Апл
     * @param bool $debug
     * @return 
     */
    public function unloadMarks($debug = false)
    {
        $url = $this->aplApi().'unload-marks?api='.$this->aplApiKey();

        $client = new Client();
        $client->setUri($url);
        $client->setMethod('GET');
        $client->setOptions(['timeout' => 60]);

        $response = $client->send();
        $body = $response->getBody();

//        var_dump($body); exit;
        try{
            $result = json_decode($body, true);
        } catch (\Laminas\Json\Exception\RuntimeException $ex) {
            var_dump($ex->getMessage());
            var_dump($body);
            //exit;
        }
//        var_dump($result); exit;
        
        if ($debug){
            //var_dump($result);
        }

        if (is_array($result)){
            foreach ($result as $data){
                $mark = $this->markManager->addMark($data);
                if ($mark){ 
//                    var_dump($mark->getAplId());
                    $this->unloadedMark($mark->getAplId());
                }    
            }    
        } 
        
        return;
    }
    
    /**
     * Обновить статус загруженной маркировки
     * @param integer $aplMarkId
     * @return boolean
     */
    public function unloadedMark($aplMarkId)
    {
        $result = true;
        if (is_numeric($aplMarkId)){
            $url = $this->aplApi().'aa-mark?api='.$this->aplApiKey();

            $post = [
                'markId' => $aplMarkId,
            ];
            
            $client = new Client();
            $client->setUri($url);
            $client->setMethod('POST');
            $client->setParameterPost($post);

            $result = $ok = FALSE;
            try{
                $response = $client->send();
//                var_dump($response->getBody()); exit;
                if ($response->isOk()) {
                    $result = $ok = TRUE;
                }
            } catch (\Laminas\Http\Client\Adapter\Exception\RuntimeException $e){
                $ok = true;
            } catch (\Laminas\Http\Client\Adapter\Exception\TimeoutException $e){
                $ok = true;
            }    
            
            if ($ok){
            }

            unset($post);
        }    
        return $result;        
    }
    
    /**
     * Проверка маркировки на выбыл
     */
    public function checkMarks()
    {
       $marks = $this->entityManager->getRepository(Mark::class)
                ->findForCheckMark31();
       
        return $this->markManager->signQr($marks);
    }
    
}
