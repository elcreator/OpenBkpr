<?php
declare(strict_types=1);
/**
 * @author Artur Kyryliuk <mail@artur.work>
 */
namespace App\TargetFormat;
use App\Model;
use App\Model\AccountInfo;

class Camt053_1_02 extends AbstractTargetFormat
{
    const DT_FORMAT = 'Y-m-d\TH:i:s';
    const DATE_FORMAT = 'Y-m-d';
    
    private string $extension = 'camt053.xml';
    private \DOMDocument $xmlDoc;
    private string $namespace = 'urn:iso:std:iso:20022:tech:xsd:camt.053.001.02';
    
    public function __construct()
    {
        $this->xmlDoc = new \DOMDocument('1.0', 'UTF-8');
        $this->xmlDoc->formatOutput = true;
    }
    
    /**
     * @param Model\Transaction[] $transactions
     * @param AccountInfo $accountInfo
     * @param Model\Period $period
     * @return false|string
     * @throws \DOMException
     */
    public function generateFromTransactions(array $transactions, AccountInfo $accountInfo,
        Model\Period $period): false|string
    {
        $document = $this->xmlDoc->createElementNS($this->namespace, 'Document');
        $this->xmlDoc->appendChild($document);
        
        $statement = $this->xmlDoc->createElement('BkToCstmrStmt');
        $document->appendChild($statement);
        
        $this->addGroupHeader($statement);
        $this->addStatement($statement, $transactions, $accountInfo, $period);
        
        return $this->xmlDoc->saveXML();
    }
    
    private function addGroupHeader(\DOMElement $parent): void
    {
        $grpHdr = $this->xmlDoc->createElement('GrpHdr');
        $parent->appendChild($grpHdr);
        
        // Message ID - using timestamp and random number
        $msgId = date('Ymd') . '-STMT-' . sprintf('%06d', rand(0, 999999));
        $grpHdr->appendChild($this->xmlDoc->createElement('MsgId', $msgId));
        
        // Creation Date Time
        $grpHdr->appendChild($this->createDateTimeNode('CreDtTm'));
        
        // Pagination
        $msgPgntn = $this->xmlDoc->createElement('MsgPgntn');
        $grpHdr->appendChild($msgPgntn);
        $msgPgntn->appendChild($this->xmlDoc->createElement('PgNb', '1'));
        $msgPgntn->appendChild($this->xmlDoc->createElement('LastPgInd', 'true'));
    }
    
    private function createDateTimeNode(string $name, ?\DateTimeImmutable $dateTime = null): \DOMElement
    {
        if (is_null($dateTime)) {
            $dateTime = new \DateTimeImmutable();
        }
        return $this->xmlDoc->createElement($name, $dateTime->format(self::DT_FORMAT));
    }
    
    private function createDateNode(string $name, ?\DateTimeImmutable $date = null): \DOMElement
    {
        if (is_null($date)) {
            $date = new \DateTimeImmutable();
        }
        return $this->xmlDoc->createElement($name, $date->format(self::DATE_FORMAT));
    }
    
    /**
     * @param \DOMElement $parent
     * @param Model\Transaction[] $transactions
     * @param Model\AccountInfo $accountInfo
     * @param Model\Period $period
     * @return void
     * @throws \DOMException
     */
    private function addStatement(\DOMElement $parent, array $transactions, Model\AccountInfo $accountInfo, Model\Period $period): void
    {
        $stmt = $this->xmlDoc->createElement('Stmt');
        $parent->appendChild($stmt);
        
        // Statement ID
        $stmtId = date('Ymd') . '-STMT-' . sprintf('%06d', rand(0, 999999));
        $stmt->appendChild($this->xmlDoc->createElement('Id', $stmtId));
        
        // Creation Date Time
        $stmt->appendChild($this->createDateTimeNode('CreDtTm'));
        
        // Date range
        $frToDt = $this->xmlDoc->createElement('FrToDt');
        $stmt->appendChild($frToDt);
        $frToDt->appendChild($this->createDateTimeNode('FrDtTm', $period->fromDate));
        $frToDt->appendChild($this->createDateTimeNode('ToDtTm', $period->toDate));
        
        // Add account information
        $this->addAccountInformation($stmt, $accountInfo);
        
        // Calculate balances
        $openingBalance = 0;
        $closingBalance = $this->calculateClosingBalance($transactions, $openingBalance);
        
        // Add balances
        $this->addBalance($stmt, 'OPBD', $openingBalance, $period->fromDate);
        $this->addBalance($stmt, 'CLBD', $closingBalance, $period->toDate);
        
        // Add entries for each transaction
        foreach ($transactions as $transaction) {
            $this->addEntry($stmt, $transaction);
        }
    }
    
    private function addAccountInformation(\DOMElement $parent, Model\AccountInfo $accountInfo): void
    {
        $acct = $this->xmlDoc->createElement('Acct');
        $parent->appendChild($acct);
        
        $id = $this->xmlDoc->createElement('Id');
        $acct->appendChild($id);
        
        // Add IBAN or other format of account number
        if (preg_match('/^[A-Z]{2}[0-9]{2}/', $accountInfo->accountNumber)) {
            $id->appendChild($this->xmlDoc->createElement('IBAN', $accountInfo->accountNumber));
        } else {
            $otherId = $this->xmlDoc->createElement('Othr');
            $otherId->appendChild($this->xmlDoc->createElement('Id', $accountInfo->accountNumber));
            $id->appendChild($otherId);
        }
        
        // Add owner information
        $owner = $this->xmlDoc->createElement('Ownr');
        $acct->appendChild($owner);
        $owner->appendChild($this->xmlDoc->createElement('Nm', $accountInfo->ownerName));
        
        // Add servicer (bank) information
        $svcr = $this->xmlDoc->createElement('Svcr');
        $acct->appendChild($svcr);
        
        $finInstnId = $this->xmlDoc->createElement('FinInstnId');
        $svcr->appendChild($finInstnId);
        $finInstnId->appendChild($this->xmlDoc->createElement('Nm', $accountInfo->bankName ?? 'BANK'));
        
        // Add postal address if available
        if (!empty($accountInfo->bankCountry)) {
            $pstlAdr = $this->xmlDoc->createElement('PstlAdr');
            $finInstnId->appendChild($pstlAdr);
            $pstlAdr->appendChild($this->xmlDoc->createElement('Ctry', $accountInfo->bankCountry));
        }
    }
    
    /**
     * Calculate closing balance
     */
    private function calculateClosingBalance(array $transactions, float $openingBalance): float
    {
        $totalTransactions = array_sum(array_map(fn($t) => $t->amount, $transactions));
        return $openingBalance + $totalTransactions;
    }
    
    private function addBalance(\DOMElement $parent, string $balanceType, float $amount, \DateTimeImmutable $date): void
    {
        $bal = $this->xmlDoc->createElement('Bal');
        $parent->appendChild($bal);
        
        // Balance type
        $tp = $this->xmlDoc->createElement('Tp');
        $bal->appendChild($tp);
        $cdOrPrtry = $this->xmlDoc->createElement('CdOrPrtry');
        $tp->appendChild($cdOrPrtry);
        $cdOrPrtry->appendChild($this->xmlDoc->createElement('Cd', $balanceType));
        
        // Amount
        $amtElement = $this->xmlDoc->createElement('Amt', (string)abs($amount));
        $amtElement->setAttribute('Ccy', 'USD');
        $bal->appendChild($amtElement);
        
        // Credit/Debit indicator
        $bal->appendChild($this->xmlDoc->createElement('CdtDbtInd', $amount >= 0 ? 'CRDT' : 'DBIT'));
        
        // Date
        $dt = $this->xmlDoc->createElement('Dt');
        $bal->appendChild($dt);
        $dt->appendChild($this->createDateNode('Dt', $date));
    }
    
    private function addEntry(\DOMElement $parent, Model\Transaction $transaction): void
    {
        $entry = $this->xmlDoc->createElement('Ntry');
        $parent->appendChild($entry);
        
        // Entry reference
        if (!empty($transaction->id)) {
            $entry->appendChild($this->xmlDoc->createElement('NtryRef', $this->formatId($transaction->id)));
        }
        
        // Amount
        $amt = $this->xmlDoc->createElement('Amt', (string)abs($transaction->amount));
        $amt->setAttribute('Ccy', 'USD');
        $entry->appendChild($amt);
        
        // Credit/Debit indicator
        $entry->appendChild($this->xmlDoc->createElement('CdtDbtInd', $transaction->amount >= 0 ? 'CRDT' : 'DBIT'));
        
        // Status
        $entry->appendChild($this->xmlDoc->createElement('Sts', 'BOOK'));
        
        // Booking Date
        $bookgDt = $this->xmlDoc->createElement('BookgDt');
        $entry->appendChild($bookgDt);
        $bookgDt->appendChild($this->createDateTimeNode('DtTm', $transaction->postedAt));
        
        // Value Date
        $valDt = $this->xmlDoc->createElement('ValDt');
        $entry->appendChild($valDt);
        $valDt->appendChild($this->createDateNode('Dt', $transaction->createdAt));
        
        // Account servicer reference (optional)
        if (!empty($transaction->reference)) {
            $entry->appendChild($this->xmlDoc->createElement('AcctSvcrRef', $this->formatId($transaction->reference)));
        }
        
        // Entry Details
        $this->addEntryDetails($entry, $transaction);
        
        // Additional entry information
        if (!empty($transaction->note)) {
            $entry->appendChild($this->xmlDoc->createElement('AddtlNtryInf', $transaction->note));
        }
    }
    
    private function addEntryDetails(\DOMElement $parent, Model\Transaction $transaction): void
    {
        $entryDtls = $this->xmlDoc->createElement('NtryDtls');
        $parent->appendChild($entryDtls);
        
        // Transaction Details
        $txDtls = $this->xmlDoc->createElement('TxDtls');
        $entryDtls->appendChild($txDtls);
        
        // Related Parties
        $this->addRelatedParties($txDtls, $transaction);
    }
    
    private function addRelatedParties(\DOMElement $parent, Model\Transaction $transaction): void
    {
        if (empty($transaction->counterpartyName)) {
            return;
        }
        
        $relatedParties = $this->xmlDoc->createElement('RltdPties');
        $parent->appendChild($relatedParties);
        
        // Add debtor/creditor information based on transaction type
        if ($transaction->amount >= 0) {
            // Credit transaction - counterparty is debtor (sender)
            $debtor = $this->xmlDoc->createElement('Dbtr');
            $relatedParties->appendChild($debtor);
            $debtor->appendChild($this->xmlDoc->createElement('Nm', $transaction->counterpartyName));
        } else {
            // Debit transaction - counterparty is creditor (receiver)
            $creditor = $this->xmlDoc->createElement('Cdtr');
            $relatedParties->appendChild($creditor);
            $creditor->appendChild($this->xmlDoc->createElement('Nm', $transaction->counterpartyName));
        }
    }
    
    private static function formatId(string $id): string
    {
        if (strlen($id) <= 35) {
            return $id;
        }
        $alphanumeric = preg_replace('/[^a-zA-Z0-9]/', '', $id);
        return strlen($alphanumeric) <= 35 ? $alphanumeric : md5($id);
    }
    
    public function getExtension(): string
    {
        return $this->extension;
    }
}