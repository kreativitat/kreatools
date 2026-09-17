<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Atomic, entity-scoped monthly salary settlement using native business objects. */
class KreaToolsMonthlySettlement
{
    /** @var DoliDB */
    private $db;

    /** @param DoliDB $db Database connection */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Preview or create one paid receipt. Identical replays return verified existing IDs.
     *
     * @param User  $actor Authenticated caller
     * @param array $data Employee ID, YYYY-MM period, decimal amount, optional preview
     * @return array
     */
    public function execute($actor, $data)
    {
        global $conf;
        if (!$actor || !empty($actor->socid) || !$actor->hasRight('salaries', 'readall')
            || !$actor->hasRight('salaries', 'write') || !$actor->hasRight('banque', 'lire')
            || !$actor->hasRight('banque', 'modifier')) {
            throw new RuntimeException('Salary read-all/write and bank read/write permissions required', 403);
        }
        if (!isModEnabled('salaries') || !isModEnabled('bank')) {
            throw new RuntimeException('Salary and bank modules must be enabled', 409);
        }
        if (!is_array($data) || array_diff(array_keys($data), array('employee_id', 'period', 'amount', 'preview', 'correct_payment_date'))) {
            throw new InvalidArgumentException('Unexpected settlement fields', 400);
        }
        $employee = isset($data['employee_id']) ? $data['employee_id'] : null;
        $period = isset($data['period']) ? $data['period'] : null;
        $amount = isset($data['amount']) ? $data['amount'] : null;
        if (!is_int($employee) || $employee < 1 || !is_string($period)
            || !preg_match('/^(20[0-9]{2})-(0[1-9]|1[0-2])$/D', $period, $matches)
            || !is_string($amount) || !preg_match('/^[0-9]{1,9}\.[0-9]{2}$/D', $amount) || (float) $amount <= 0
            || (isset($data['preview']) && !is_bool($data['preview']))
            || (isset($data['correct_payment_date']) && !is_bool($data['correct_payment_date']))) {
            throw new InvalidArgumentException('Require positive integer employee_id, YYYY-MM period and positive amount string with two decimals', 400);
        }
        $preview = !isset($data['preview']) || $data['preview'];
        $correctDate = !empty($data['correct_payment_date']);
        $entity = (int) $conf->entity;
        if ($entity < 1 || strtoupper((string) $conf->currency) !== 'EUR') {
            throw new RuntimeException('An active EUR entity is required', 409);
        }
        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $start = dol_mktime(0, 0, 0, $month, 1, $year, 'tzserver');
        $end = dol_get_first_hour(dol_get_last_day($year, $month, 'tzserver'), 'tzserver');
        $paymentDate = dol_mktime(0, 0, 0, $month === 12 ? 1 : $month + 1, 1, $month === 12 ? $year + 1 : $year, 'tzserver');
        $key = 'MONTHLY_SETTLEMENT:'.$entity.':'.$employee.':'.$period;
        $base = array('entity' => $entity, 'employee_id' => $employee, 'period' => $period,
            'amount' => $amount, 'label' => 'Monthly Settlement', 'payment_date' => dol_print_date($paymentDate, '%Y-%m-%d', 'tzserver'),
            'payment_code' => 'LIQ', 'account_ref' => 'CX_A', 'key' => $key);
        if (!empty($this->db->transaction_opened)) {
            throw new RuntimeException('Settlement requires its own outer transaction', 409);
        }
        if (!$this->db->begin()) {
            throw new RuntimeException('Could not start settlement transaction', 500);
        }
        try {
            // Serialize this endpoint for the employee, including shared employees and account changes.
            $people = $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE rowid='.$employee
                .' AND entity IN (0,'.$entity.') AND statut=1 AND employee=1'.($preview ? '' : ' FOR UPDATE'));
            if (count($people) !== 1) {
                throw new RuntimeException('Active employee is not available in this entity', 409);
            }
            $accounts = $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX."bank_account WHERE entity=".$entity
                ." AND ref='CX_A' AND clos=0 AND courant=2 AND currency_code='EUR'".($preview ? '' : ' FOR UPDATE'));
            if (count($accounts) !== 1) {
                throw new RuntimeException('Exactly one active EUR CX_A cash account is required in this entity', 409);
            }
            $account = (int) $accounts[0]->rowid;
            // Respect Dolibarr's shared payment dictionary visibility.
            $modes = $this->rows('SELECT id FROM '.MAIN_DB_PREFIX."c_paiement WHERE code='LIQ' AND active=1 AND entity IN (".getEntity('c_paiement').')');
            if (count($modes) !== 1) {
                throw new RuntimeException('An active LIQ cash payment method is required', 409);
            }
            $mode = (int) $modes[0]->id;
            $base['account_id'] = $account;
            // Any receipt for this employee and exact period requires reconciliation, even legacy labels.
            $existing = $this->rows('SELECT rowid, label, note, amount FROM '.MAIN_DB_PREFIX.'salary WHERE entity='.$entity
                .' AND fk_user='.$employee." AND ((datesp='".$this->db->idate($start)."' AND dateep='".$this->db->idate($end)
                ."') OR note='".$this->db->escape($key)."')".($preview ? '' : ' FOR UPDATE'));
            if ($existing) {
                if (count($existing) !== 1 || $existing[0]->label !== 'Monthly Settlement'
                    || $existing[0]->note !== $key || !$this->sameAmount($existing[0]->amount, $amount)) {
                    throw new RuntimeException('Existing employee receipt conflicts with this settlement; reconcile before retrying', 409);
                }
                $salaryId = (int) $existing[0]->rowid;
                if ($correctDate) {
                    $dates = $this->rows('SELECT datep FROM '.MAIN_DB_PREFIX.'payment_salary WHERE fk_salary='.$salaryId
                        .' AND entity='.$entity.($preview ? '' : ' FOR UPDATE'));
                    if (count($dates) !== 1) {
                        throw new RuntimeException('Exactly one salary payment is required for date correction', 409);
                    }
                    $oldDate = substr($dates[0]->datep, 0, 10);
                    if ($oldDate !== $period.'-01' && $oldDate !== $base['payment_date']) {
                        throw new RuntimeException('Existing payment date is outside this correction contract', 409);
                    }
                    $before = $base;
                    $before['payment_date'] = $oldDate;
                    $result = $this->verify($salaryId, $before, $start, $end, $mode);
                    $result['status'] = 'existing';
                    if ($oldDate !== $base['payment_date']) {
                        $bankId = (int) $result['bank_line_id'];
                        $bank = $this->rows('SELECT rowid, rappro FROM '.MAIN_DB_PREFIX.'bank WHERE rowid='.$bankId
                            .' AND fk_account='.$account.($preview ? '' : ' FOR UPDATE'));
                        if (count($bank) !== 1 || (int) $bank[0]->rappro !== 0) {
                            throw new RuntimeException('Reconciled cash entries cannot be redated', 409);
                        }
                        $posted = $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'accounting_bookkeeping WHERE entity='.$entity
                            ." AND doc_type='bank' AND fk_doc=".$bankId);
                        if ($posted) {
                            throw new RuntimeException('Posted accounting entries must be reconciled before date correction', 409);
                        }
                        // Native updatePaymentDate follows bank_url; reject unexpected extra target links.
                        $targets = $this->rows('SELECT fk_bank FROM '.MAIN_DB_PREFIX."bank_url WHERE type='payment_salary' AND url_id=".(int) $result['payment_id']);
                        if (count($targets) !== 1 || (int) $targets[0]->fk_bank !== $bankId) {
                            throw new RuntimeException('Ambiguous bank links prevent date correction', 409);
                        }
                        if (!$preview) {
                            $payment = new PaymentSalary($this->db);
                            if ($payment->fetch((int) $result['payment_id']) <= 0 || $payment->updatePaymentDate($paymentDate) !== 0) {
                                throw new RuntimeException('Native payment date correction failed', 500);
                            }
                            $result = $this->verify($salaryId, $base, $start, $end, $mode);
                        }
                        $result['previous_payment_date'] = $oldDate;
                        $result['payment_date'] = $base['payment_date'];
                        $result['status'] = $preview ? 'ready_to_correct' : 'corrected';
                    }
                } else {
                    $result = $this->verify($salaryId, $base, $start, $end, $mode);
                    $result['status'] = 'existing';
                }
            } elseif ($correctDate) {
                throw new RuntimeException('Date correction requires an existing settlement', 409);
            } elseif ($preview) {
                $result = $base + array('status' => 'ready');
            } else {
                $salary = new Salary($this->db);
                $salary->fk_user = $employee;
                $salary->label = 'Monthly Settlement';
                $salary->note = $key;
                $salary->amount = $amount;
                $salary->datesp = $start;
                $salary->dateep = $end;
                $salary->type_payment = $mode;
                $salary->accountid = $account;
                if ($salary->create($actor) <= 0) {
                    throw new RuntimeException('Native salary creation failed', 500);
                }
                $payment = new PaymentSalary($this->db);
                $payment->fk_salary = $salary->id;
                $payment->datep = $paymentDate;
                $payment->datev = $paymentDate;
                $payment->fk_typepayment = $mode;
                $payment->amounts = array($salary->id => $amount);
                $payment->note = $key;
                $payment->num_payment = '';
                if ($payment->create($actor, 1) <= 0) {
                    throw new RuntimeException('Native salary payment creation failed', 500);
                }
                if ($payment->addPaymentToBank($actor, 'payment_salary', 'Monthly Settlement', $account, '', '') <= 0) {
                    throw new RuntimeException('Native salary bank linking failed', 500);
                }
                $result = $this->verify((int) $salary->id, $base, $start, $end, $mode);
                $result['status'] = 'created';
            }
            if (!$this->db->commit()) {
                throw new RuntimeException('Settlement commit failed; verify state before retrying', 500);
            }
            dol_syslog(__METHOD__.' entity='.$entity.' employee='.$employee.' period='.$period.' status='.$result['status'], LOG_INFO);
            return $result;
        } catch (Throwable $error) {
            do {
                $this->db->rollback();
            } while ($this->db->transaction_opened > 0);
            dol_syslog(__METHOD__.' rolled back entity='.$entity.' employee='.$employee.' period='.$period, LOG_ERR);
            throw $error;
        }
    }

    /** @param string $sql Scoped read query @return array */
    private function rows($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) {
            throw new RuntimeException('Settlement database read failed', 500);
        }
        $rows = array();
        while ($row = $this->db->fetch_object($result)) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** @param mixed $left Amount @param mixed $right Amount @return bool */
    private function sameAmount($left, $right)
    {
        return number_format((float) $left, 2, '.', '') === number_format((float) $right, 2, '.', '');
    }

    /**
     * Verify all financial links before commit and on every replay.
     * @param int $id Salary ID
     * @param array $base Expected values
     * @param int $start Period start / payment date
     * @param int $end Period end
     * @param int $mode Cash dictionary ID
     * @return array
     */
    private function verify($id, $base, $start, $end, $mode)
    {
        $entity = (int) $base['entity'];
        $rows = $this->rows('SELECT s.paye, s.amount, s.datesp, s.dateep, s.fk_user, s.label, s.note,'
            .' p.rowid as payment_id, p.amount as payment_amount, p.datep, p.fk_typepayment,'
            .' b.rowid as bank_id, b.amount as bank_amount, b.fk_account, b.dateo, b.datev, b.fk_type as type, b.label as bank_label'
            .' FROM '.MAIN_DB_PREFIX.'salary s LEFT JOIN '.MAIN_DB_PREFIX.'payment_salary p ON p.fk_salary=s.rowid AND p.entity=s.entity'
            .' LEFT JOIN '.MAIN_DB_PREFIX.'bank b ON b.rowid=p.fk_bank'
            .' LEFT JOIN '.MAIN_DB_PREFIX.'bank_account a ON a.rowid=b.fk_account AND a.entity=s.entity'
            .' WHERE s.rowid='.$id.' AND s.entity='.$entity.' AND a.rowid='.(int) $base['account_id']);
        if (count($rows) !== 1) {
            throw new RuntimeException('Settlement must have exactly one linked payment and cash entry', 409);
        }
        $r = $rows[0];
        $payments = $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'payment_salary WHERE fk_salary='.$id);
        // payment_salary is scoped through the already verified salary; include unexpected foreign-entity children to detect corruption.
        if (count($payments) !== 1 || (int) $r->paye !== 1 || (int) $r->fk_user !== (int) $base['employee_id']
            || $r->label !== 'Monthly Settlement' || $r->note !== $base['key']
            || !$this->sameAmount($r->amount, $base['amount']) || !$this->sameAmount($r->payment_amount, $base['amount'])
            || !$this->sameAmount($r->bank_amount, -(float) $base['amount']) || (int) $r->fk_typepayment !== $mode
            || $r->type !== 'LIQ' || $r->bank_label !== 'Monthly Settlement'
            || substr($r->datesp, 0, 10) !== substr($this->db->idate($start), 0, 10)
            || substr($r->dateep, 0, 10) !== substr($this->db->idate($end), 0, 10)
            || substr($r->datep, 0, 10) !== $base['payment_date']
            || substr($r->dateo, 0, 10) !== $base['payment_date'] || substr($r->datev, 0, 10) !== $base['payment_date']) {
            throw new RuntimeException('Settlement financial readback mismatch', 409);
        }
        $links = $this->rows('SELECT type, url_id FROM '.MAIN_DB_PREFIX.'bank_url WHERE fk_bank='.(int) $r->bank_id);
        $paymentLink = false;
        $employeeLink = false;
        foreach ($links as $link) {
            $paymentLink = $paymentLink || ($link->type === 'payment_salary' && (int) $link->url_id === (int) $r->payment_id);
            $employeeLink = $employeeLink || ($link->type === 'user' && (int) $link->url_id === (int) $base['employee_id']);
        }
        if (!$paymentLink || !$employeeLink) {
            throw new RuntimeException('Settlement bank navigation links missing', 409);
        }
        return $base + array('salary_id' => $id, 'payment_id' => (int) $r->payment_id, 'bank_line_id' => (int) $r->bank_id, 'paid' => true);
    }
}
