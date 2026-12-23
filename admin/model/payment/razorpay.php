<?php
namespace Opencart\Admin\Model\Extension\Razorpay\Payment;

use Opencart\Admin\Controller\Extension\Razorpay\Payment\MPDO;

if(class_exists('mPDO')  === false)
{
    require_once __DIR__ . "../../../../system/library/db/mPDO.php";
}

class Razorpay extends \Opencart\System\Engine\Model {
    // null = not checked yet, true = column ready, false = column unavailable.
    private $planCurrencyColumnState = null;

	public function __construct(\Opencart\System\Engine\Registry $registry)
    {
        parent::__construct($registry);
        $this->rzpPdo = new mPDO(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
    }

	public function createTables()
    {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."razorpay_plans` (
            `entity_id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
            `plan_id` varchar(40) NOT NULL,
            `plan_currency` varchar(3) NOT NULL DEFAULT '',
            `recurring_id` int(11) NOT NULL,
            `opencart_product_id` int(11) NOT NULL,
            `plan_name` varchar(255) NOT NULL,
            `plan_desc` varchar(255) NOT NULL,
            `plan_type` varchar(30) NOT NULL,
            `plan_frequency` int(11) NOT NULL DEFAULT 1,
            `plan_bill_cycle` varchar(255) NOT NULL,
            `plan_trial` decimal(10,0) NOT NULL DEFAULT 0,
            `plan_bill_amount` decimal(10,0) NOT NULL DEFAULT 0,
            `plan_addons` decimal(10,0) NOT NULL DEFAULT 0,
            `plan_status` int(11) NOT NULL DEFAULT 1,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`entity_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;"
        );

        $this->ensurePlanCurrencyColumn();

        $this->db->query(
            "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."razorpay_subscriptions` (
                `entity_id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                `plan_entity_id` int(11) NOT NULL,
                `subscription_id` varchar(30) NOT NULL,
                `product_id` int(11) NOT NULL,
                `order_id` int(11) NOT NULL,
                `razorpay_customer_id` varchar(30) NOT NULL,
                `opencart_user_id` int(11) NOT NULL,
                `status` varchar(30) NOT NULL,
                `updated_by` varchar(30) NOT NULL,
                `qty` int(11) NOT NULL DEFAULT '0',
                `total_count` int(11) NOT NULL DEFAULT '0',
                `paid_count` int(11) NOT NULL DEFAULT '0',
                `remaining_count` int(11) NOT NULL DEFAULT '0',
                `auth_attempts` int(11) NOT NULL DEFAULT '0',
                `start_at` timestamp NULL,
                `end_at` timestamp NULL,
                `subscription_created_at` timestamp NULL,
                `next_charge_at` timestamp NULL,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`entity_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;"
        );
    }

    public function ensurePlanCurrencyColumn()
    {
        if ($this->planCurrencyColumnState === true)
        {
            return;
        }

        if ($this->planCurrencyColumnState === false)
        {
            throw new \Exception('The plan_currency column is not available.');
        }

        $table = DB_PREFIX . "razorpay_plans";

        try
        {
            if (!$this->planCurrencyColumnExists($table))
            {
                $this->db->query("ALTER TABLE `" . $table . "` ADD `plan_currency` varchar(3) NOT NULL DEFAULT '' AFTER `plan_id`");

                // Verify instead of trusting the driver: a failed ALTER does not
                // always raise on PHP 8.0 or with a lenient mysqli setting.
                if (!$this->planCurrencyColumnExists($table))
                {
                    throw new \Exception('The plan_currency column could not be added.');
                }
            }
        }
        catch (\Exception $e)
        {
            // A concurrent request may have added the column between the probe
            // and the ALTER, which fails with "duplicate column".
            if ($this->planCurrencyColumnExists($table))
            {
                $this->planCurrencyColumnState = true;

                return;
            }

            $this->planCurrencyColumnState = false;

            throw $e;
        }

        $this->planCurrencyColumnState = true;
    }

    private function planCurrencyColumnExists($table)
    {
        $columns = $this->db->query("SHOW COLUMNS FROM `" . $table . "` WHERE `Field` = 'plan_currency'");

        return is_object($columns) and !empty($columns->num_rows);
    }

    public function dropTables()
    {
        $this->rzpPdo->prepare("DROP TABLE IF EXISTS `" . DB_PREFIX . "razorpay_plans`");
        $this->rzpPdo->execute();

        $this->rzpPdo->prepare("DROP TABLE IF EXISTS `" . DB_PREFIX . "razorpay_subscriptions`");
        $this->rzpPdo->execute();
    }

    public function getPlans($data = array())
    {
        $sql = "SELECT * FROM `" . DB_PREFIX . "razorpay_plans` p";
        $sql .=" LEFT JOIN " . DB_PREFIX . "product_description op ON (op.product_id = p.opencart_product_id)";
        $sql .= " WHERE entity_id > '0'";

        if (!empty($data['filter_plan_id']))
        {
            $sql .= " AND p.plan_id = :filter_plan_id";
        }
        if (!empty($data['filter_plan_status']))
        {
            $sql .= " AND p.plan_status = :filter_plan_status";
        }
        if (!empty($data['filter_plan_name'])) {
            $sql .= " AND p.plan_name LIKE :filter_plan_name";
        }

        if (!empty($data['filter_date_created']))
        {
            $sql .= " AND DATE(p.created_at) = :filter_date_created";
        }

        $sort_data = array(
            'p.plan_id',
            'p.created_at',
            'p.plan_status'
        );

        if (isset($data['sort']) and
            in_array($data['sort'], $sort_data))
        {
            $sql .= " ORDER BY " . $data['sort'];
        }
        else
        {
            $sql .= " ORDER BY p.entity_id";
        }

        if (isset($data['order']) and
            ($data['order'] == 'DESC'))
        {
            $sql .= " DESC";
        }
        else
        {
            $sql .= " ASC";
        }

        if (isset($data['start']) or isset($data['limit']))
        {
            if ($data['start'] < 0)
            {
                $data['start'] = 0;
            }

            if ($data['limit'] < 1)
            {
                $data['limit'] = 20;
            }

            $sql .= " LIMIT " . (int)$data['start'] . "," . (int)$data['limit'];
        }

        $this->rzpPdo->prepare($sql);

        if (empty($data['filter_plan_id']) === false)
        {
            $this->rzpPdo->bindParam(':filter_plan_id', $this->db->escape($data['filter_plan_id']));
        }
        if (empty($data['filter_plan_status']) === false)
        {
            $this->rzpPdo->bindParam(':filter_plan_status', (int)$data['filter_plan_status']);
        }
        if (empty($data['filter_plan_name']) === false)
        {
            $this->rzpPdo->bindParam(':filter_plan_name', '%' . $this->db->escape($data['filter_plan_name']) . '%');
        }

        if (empty($data['filter_date_created']) === false)
        {
            $this->rzpPdo->bindParam(':filter_date_created', DATE($this->db->escape($data['filter_date_created'])));
        }
        $query = $this->rzpPdo->execute();

        return $query->rows;
    }

    public function getTotalPlan($data = array())
    {
        $sql = "SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "razorpay_plans` p";
        $sql .= " LEFT JOIN " . DB_PREFIX . "product_description op ON (op.product_id = p.opencart_product_id)";
        $filter_plan_id_params = array();

        if (!empty($data['filter_plan_id']))
        {
            $implode = array();

            foreach (explode(',', $data['filter_plan_id']) as $index => $plan_id)
            {
                $parameter = ':filter_plan_id_' . $index;
                $implode[] = "plan_id = {$parameter}";
                $filter_plan_id_params[$parameter] = $plan_id;
            }

            if ($implode)
            {
                $sql .= " WHERE (" . implode(" OR ", $implode) . ")";
            }
        }
        elseif (isset($data['filter_plan_name']) and
            $data['filter_plan_name'] !== '')
        {
            $sql .= " WHERE plan_name = :filter_plan_name";
        }
        else
        {
            $sql .= " WHERE plan_name > '0'";
        }

        if (!empty($data['filter_plan_status']))
        {
            $sql .= " AND plan_status = :filter_plan_status";
        }
        if (!empty($data['filter_date_created']))
        {
            $sql .= " AND DATE(p.created_at) = :filter_date_created";
        }

        $this->rzpPdo->prepare($sql);

        foreach ($filter_plan_id_params as $parameter => &$plan_id)
        {
            $this->rzpPdo->bindParam($parameter, $plan_id);
        }
        unset($plan_id);

        if (isset($data['filter_plan_name']) and
            $data['filter_plan_name'] !== '')
        {
            $this->rzpPdo->bindParam(':filter_plan_name', $this->db->escape($data['filter_plan_name']));
        }
        if (empty($data['filter_plan_status']) === false)
        {
            $this->rzpPdo->bindParam(':filter_plan_status', (int)$data['filter_plan_status']);
        }
        if (empty($data['filter_date_created']) === false)
        {
            $this->rzpPdo->bindParam(':filter_date_created', DATE($this->db->escape($data['filter_date_created'])));
        }
        $query = $this->rzpPdo->execute();

        return $query->row['total'];
    }

    public function addPlan($data, $plan_id, $plan_currency = '')
    {
        $plan_currency = strtoupper(trim((string)$plan_currency));

        if (preg_match('/^[A-Z]{3}$/', $plan_currency) !== 1)
        {
            $plan_currency = '';
        }

        $columns = "plan_name = :plan_name, plan_desc = :plan_desc, plan_id = :plan_id";
        $storeCurrency = false;

        try
        {
            $this->ensurePlanCurrencyColumn();

            $columns .= ", plan_currency = :plan_currency";
            $storeCurrency = true;
        }
        catch (\Exception $e)
        {
            // The table cannot store the currency yet. Plan creation still
            // succeeds: the storefront resolves the currency from the plan API.
            $this->log->write("Razorpay: plan_currency not stored for plan " . $plan_id . ": " . $e->getMessage());
        }

        $this->rzpPdo->prepare("INSERT INTO " . DB_PREFIX . "razorpay_plans SET " . $columns . ", opencart_product_id = :product_id, plan_type = :plan_type, plan_frequency = :billing_frequency, plan_bill_cycle = :billing_cycle, plan_trial = :plan_trial, plan_bill_amount = :billing_amount, plan_addons = :plan_addons, plan_status = :plan_status, created_at = NOW()");

        $this->rzpPdo->bindParam(':plan_name', $this->db->escape($data['plan_name']));
        $this->rzpPdo->bindParam(':plan_desc', $this->db->escape($data['plan_desc']));
        $this->rzpPdo->bindParam(':plan_id', $this->db->escape($plan_id));

        if ($storeCurrency === true)
        {
            $this->rzpPdo->bindParam(':plan_currency', $plan_currency);
        }

        $this->rzpPdo->bindParam(':product_id', $this->db->escape($data['product_id']));
        $this->rzpPdo->bindParam(':plan_type', $this->db->escape($data['plan_type']));
        $this->rzpPdo->bindParam(':billing_frequency', $this->db->escape($data['billing_frequency']));
        $this->rzpPdo->bindParam(':billing_cycle', (int)$data['billing_cycle']);
        $this->rzpPdo->bindParam(':plan_trial', $this->db->escape($data['plan_trial']));
        $this->rzpPdo->bindParam(':billing_amount', $this->db->escape($data['billing_amount']));
        $this->rzpPdo->bindParam(':plan_addons', $this->db->escape($data['plan_addons']));
        $this->rzpPdo->bindParam(':plan_status', (int)$data['plan_status']);

        $this->rzpPdo->execute();

        return $this->rzpPdo->getLastId();
    }

    public function updatePlanCurrency($entity_id, $plan_currency)
    {
        $this->ensurePlanCurrencyColumn();
        $plan_currency = strtoupper(trim((string)$plan_currency));

        if (preg_match('/^[A-Z]{3}$/', $plan_currency) !== 1)
        {
            return false;
        }

        $this->rzpPdo->prepare("UPDATE " . DB_PREFIX . "razorpay_plans SET plan_currency = :plan_currency WHERE entity_id = :entity_id");
        $this->rzpPdo->bindParam(':plan_currency', $plan_currency);
        $this->rzpPdo->bindParam(':entity_id', (int)$entity_id);
        $this->rzpPdo->execute();

        // mPDO reports failures through trigger_error() instead of throwing, so
        // the affected row count is the only signal that the write landed.
        return $this->rzpPdo->countAffected() > 0;
    }

    public function enablePlan($entity_id)
    {
        $this->load->model('localisation/language');

        //fetch and add in recurring table
        $this->rzpPdo->prepare("SELECT * FROM `" . DB_PREFIX . "razorpay_plans` WHERE entity_id= :entity_id and plan_status = '2'");
        $this->rzpPdo->bindParam(':entity_id', (int)$entity_id);
        $query = $this->rzpPdo->execute();
        $planData = $query->row;

        if (empty($planData) === true)
        {
            return;
        }

        $planType = $planData['plan_type'];

        if ($planType === "daily")
        {
            $frequency = "day";
        }
        else if ($planType === "weekly")
        {
            $frequency = "week";
        }
        else if ($planType === "monthly")
        {
            $frequency = "month";
        }
        else
        {
            $frequency = "yearly";
        }

        $data = array(
            'plan_name'=>$planData['plan_name'],
            'plan_entity_id'=>$entity_id,
            'status'=>1,
            'price'=>$planData['plan_bill_amount'],
            'frequency'=>$frequency,
            'duration'=>$planData['plan_frequency'],
            'cycle'=>$planData['plan_bill_cycle'],
            'trial_status'=>0,
            'trial_price'=>$planData['plan_trial'],
            'trial_frequency'=>'day',
            'trial_duration'=>0,
            'trial_cycle'=>0,
            'product_id'=>$planData['opencart_product_id'],
            'customer_group_id'=>$this->config->get('config_customer_group_id'),
            'languages'=>$this->model_localisation_language->getLanguages()
        );
        $this->addSubscription($data);

        // update status
        $this->rzpPdo->prepare("UPDATE " . DB_PREFIX . "razorpay_plans SET plan_status = '" . 1 . "'WHERE entity_id = :entity_id");
        $this->rzpPdo->bindParam(':entity_id', (int)$entity_id);
        $this->rzpPdo->execute();
    }

    public function disablePlan($entity_id)
    {
        $this->rzpPdo->prepare("UPDATE " . DB_PREFIX . "razorpay_plans SET plan_status = '" . 2 . "' WHERE entity_id = :entity_id");
        $this->rzpPdo->bindParam(':entity_id', (int)$entity_id);
        $this->rzpPdo->execute();

        //delete plan linked to product table;
        $this->deleteSubscription($entity_id);
    }

    public function deleteSubscription($entity_id)
    {
        $this->rzpPdo->prepare("SELECT * FROM `" . DB_PREFIX . "razorpay_plans` WHERE entity_id = :entity_id");
        $this->rzpPdo->bindParam(':entity_id', (int)$entity_id);
        $query = $this->rzpPdo->execute();
        $planData = $query->row;
        $subscription_plan_id = $planData['recurring_id'];

        $this->rzpPdo->prepare("Delete FROM `" . DB_PREFIX . "product_subscription` WHERE subscription_plan_id = :subscription_plan_id");
        $this->rzpPdo->bindParam(':subscription_plan_id', (int)$subscription_plan_id);
        $this->rzpPdo->execute();
    }

    public function getSubscription($data = array())
    {
        $sql = "SELECT s.*,p.plan_id,op.name,c.firstname,c.lastname FROM `" . DB_PREFIX . "razorpay_subscriptions` s";
        $sql .=" LEFT JOIN " . DB_PREFIX . "razorpay_plans p ON (p.entity_id = s.plan_entity_id)";
        $sql .=" LEFT JOIN " . DB_PREFIX . "product_description op ON (op.product_id = p.opencart_product_id)";
        $sql .=" LEFT JOIN " . DB_PREFIX . "customer c ON (s.opencart_user_id = c.customer_id )";

        $sql .= " WHERE s.entity_id > '0'";

        if (!empty($data['filter_subscription_id']))
        {
            $sql .= " AND s.subscription_id LIKE :filter_subscription_id";
        }
        if (!empty($data['filter_plan_name']))
        {
            $sql .= " AND p.plan_id LIKE :filter_plan_name";
        }
        if (!empty($data['filter_subscription_status']))
        {
            $sql .= " AND s.status LIKE :filter_subscription_status";
        }
        if (!empty($data['filter_date_created']))
        {
            $sql .= " AND DATE(s.created_at) = DATE('" . $this->db->escape($data['filter_date_created']) . "')";
        }

        $sort_data = array(
            's.subscription_id',
            's.created_at',
            's.status'
        );

        if (isset($data['sort']) and
            in_array($data['sort'], $sort_data))
        {
            $sql .= " ORDER BY " . $data['sort'];
        }
        else
        {
            $sql .= " ORDER BY p.entity_id";
        }

        if (isset($data['order']) and
            ($data['order'] == 'DESC'))
        {
            $sql .= " DESC";
        }
        else
        {
            $sql .= " ASC";
        }

        $this->rzpPdo->prepare($sql);
        if (empty($data['filter_subscription_id']) === false)
        {
            $this->rzpPdo->bindParam(':filter_subscription_id', '%' . $this->db->escape($data['filter_subscription_id']) . '%');
        }
        if (empty($data['filter_plan_name']) === false)
        {
            $this->rzpPdo->bindParam(':filter_plan_name', '%' . $this->db->escape($data['filter_plan_name']) . '%');
        }
        if (empty($data['filter_subscription_status']) === false)
        {
            $this->rzpPdo->bindParam(':filter_subscription_status', '%' . $this->db->escape($data['filter_subscription_status']) . '%');
        }
        $query = $this->rzpPdo->execute();
        
        return $query->rows;
    }

    public function getTotalSubscriptions($data = array())
    {
        $sql = "SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "razorpay_subscriptions` s";

        $sql .=" LEFT JOIN " . DB_PREFIX . "razorpay_plans p ON (p.entity_id = s.plan_entity_id)";
        $sql .=" LEFT JOIN " . DB_PREFIX . "product_description op ON (op.product_id = p.opencart_product_id)";
        $sql .=" LEFT JOIN " . DB_PREFIX . "customer c ON (s.opencart_user_id = c.customer_id )";
        $filter_subscription_id_params = array();

        if (!empty($data['filter_subscription_id']))
        {
            $implode = array();

            foreach (explode(',', $data['filter_subscription_id']) as $index => $subscription_id)
            {
                $parameter = ':filter_subscription_id_' . $index;
                $implode[] = "subscription_id = {$parameter}";
                $filter_subscription_id_params[$parameter] = $subscription_id;
            }

            if ($implode)
            {
                $sql .= " WHERE (" . implode(" OR ", $implode) . ")";
            }
        }
        elseif (isset($data['filter_plan_name']) and
            $data['filter_plan_name'] !== '')
        {
            $sql .= " WHERE plan_id = :filter_plan_name";
        }
        else
        {
            $sql .= " WHERE plan_id > '0'";
        }

        if (!empty($data['filter_date_created']))
        {
            $sql .= " AND DATE(s.created_at) = DATE('" . $this->db->escape($data['filter_date_created']) . "')";
        }

        $this->rzpPdo->prepare($sql);

        foreach ($filter_subscription_id_params as $parameter => &$subscription_id)
        {
            $this->rzpPdo->bindParam($parameter, $subscription_id);
        }
        unset($subscription_id);

        if (isset($data['filter_plan_name']) and
            $data['filter_plan_name'] !== '')
        {
            $this->rzpPdo->bindParam(':filter_plan_name', $this->db->escape($data['filter_plan_name']));
        }
        $query = $this->rzpPdo->execute();

        return $query->row['total'];
    }

    public function getSubscriptionInfo($entity_id)
    {
        $sql = "SELECT s.*,s.entity_id as sub_id,s.status as sub_status,s.created_at as sub_created,p.*,op.name,c.firstname,c.lastname FROM `" . DB_PREFIX . "razorpay_subscriptions` s";
        $sql .=" LEFT JOIN " . DB_PREFIX . "razorpay_plans p ON (p.entity_id = s.plan_entity_id)";
        $sql .=" LEFT JOIN " . DB_PREFIX . "product_description op ON (op.product_id = p.opencart_product_id)";
        $sql .=" LEFT JOIN " . DB_PREFIX . "customer c ON (s.opencart_user_id = c.customer_id )";
        $sql .= " WHERE s.entity_id = :entity_id";
        
        $this->rzpPdo->prepare($sql);
        $this->rzpPdo->bindParam(':entity_id', (int)$entity_id);
        $query = $this->rzpPdo->execute();

        return $query->row;
    }

    public function resumeSubscription($entity_id,$updated_by)
    {
        $this->rzpPdo->prepare("UPDATE " . DB_PREFIX . "razorpay_subscriptions SET status = 'active', updated_by = :updated_by WHERE entity_id = :entity_id");
        $this->rzpPdo->bindParam(':updated_by', $updated_by);
        $this->rzpPdo->bindParam(':entity_id', (int)$entity_id);
        $this->rzpPdo->execute();
    }

    public function pauseSubscription($entity_id,$updated_by)
    {
        $this->rzpPdo->prepare("UPDATE " . DB_PREFIX . "razorpay_subscriptions SET status = 'paused', updated_by = :updated_by WHERE entity_id = :entity_id");
        $this->rzpPdo->bindParam(':updated_by', $updated_by);
        $this->rzpPdo->bindParam(':entity_id', (int)$entity_id);
        $this->rzpPdo->execute();
    }

    public function cancelSubscription($entity_id,$updated_by)
    {
        $this->rzpPdo->prepare("UPDATE " . DB_PREFIX . "razorpay_subscriptions SET status = 'cancelled', updated_by = :updated_by WHERE entity_id = :entity_id");
        $this->rzpPdo->bindParam(':updated_by', $updated_by);
        $this->rzpPdo->bindParam(':entity_id', $entity_id);
        $this->rzpPdo->execute();
    }

    public function getSingleSubscription($entity_id)
    {
        $this->rzpPdo->prepare("SELECT * FROM `" . DB_PREFIX . "razorpay_subscriptions` WHERE entity_id=:entity_id");
        $this->rzpPdo->bindParam(':entity_id', $entity_id);
        $query = $this->rzpPdo->execute();
        
        return $query->row;
    }

    public function addSubscription($data)
    {
        $sql = "INSERT INTO `" . DB_PREFIX . "subscription_plan` SET `trial_frequency` = :trial_frequency,
         `trial_duration` = :trial_duration, `trial_cycle` = :trial_cycle, `trial_status` = :trial_status,
         `frequency` = :frequency, `duration` = :duration, `cycle` = :cycle, `status` = :status";

        $this->rzpPdo->prepare($sql);

        $this->rzpPdo->bindParam(':trial_frequency', $this->db->escape($data['trial_frequency']));
        $this->rzpPdo->bindParam(':trial_duration', (int)$data['trial_duration']);
        $this->rzpPdo->bindParam(':trial_cycle', (int)$data['trial_cycle']);
        $this->rzpPdo->bindParam(':trial_status', (int)$data['trial_status']);
        $this->rzpPdo->bindParam(':frequency', $this->db->escape($data['frequency']));
        $this->rzpPdo->bindParam(':duration', (int)$data['duration']);
        $this->rzpPdo->bindParam(':cycle', (int)$data['cycle']);
        $this->rzpPdo->bindParam(':status', (int)$data['status']);
        $this->rzpPdo->execute();

        $subscription_plan_id = $this->rzpPdo->getLastId();

        foreach ($data['languages'] as $language_id => $subscription_description)
        {
            $this->rzpPdo->prepare("INSERT INTO `" . DB_PREFIX . "subscription_plan_description` SET `subscription_plan_id` = :subscription_plan_id, `language_id` = :language_id, `name` = :name");
            $this->rzpPdo->bindParam(':subscription_plan_id', (int)$subscription_plan_id);
            $this->rzpPdo->bindParam(':language_id', (int)$subscription_description['language_id']);
            $this->rzpPdo->bindParam(':name', $this->db->escape($data['plan_name']));
            $this->rzpPdo->execute();
        }

        //product recurring mapping
        $this->rzpPdo->prepare("INSERT INTO `" . DB_PREFIX . "product_subscription` SET `product_id` = :product_id, `subscription_plan_id` = :subscription_plan_id, `customer_group_id` = :customer_group_id, `trial_price` = :trial_price, `price` = :price");
        $this->rzpPdo->bindParam(':product_id', (int)$data['product_id']);
        $this->rzpPdo->bindParam(':subscription_plan_id', (int)$subscription_plan_id);
        $this->rzpPdo->bindParam(':customer_group_id', (int)$data['customer_group_id']);
        $this->rzpPdo->bindParam(':trial_price', (float)$data['trial_price']);
        $this->rzpPdo->bindParam(':price', (float)$data['price']);
        $this->rzpPdo->execute();

        // update plan table with recurring id
        $update_plan = "UPDATE " . DB_PREFIX . "razorpay_plans SET recurring_id = :recurring_id WHERE entity_id = :entity_id";
        $this->rzpPdo->prepare($update_plan);
        $this->rzpPdo->bindParam(':recurring_id', (int)$subscription_plan_id);
        $this->rzpPdo->bindParam(':entity_id', (int)$data['plan_entity_id']);
        $this->rzpPdo->execute();

        //update plan price in product table
        $update_price = "UPDATE " . DB_PREFIX . "product SET price = :price WHERE product_id = :product_id";
        $this->rzpPdo->prepare($update_price);
        $this->rzpPdo->bindParam(':price', (float)$data['price']);
        $this->rzpPdo->bindParam(':product_id', (int)$data['product_id']);
        $this->rzpPdo->execute();
    }

    public function addLayout()
    {
        $this->rzpPdo->prepare("INSERT INTO " . DB_PREFIX . "layout SET name = :name");
        $this->rzpPdo->bindParam(':name', 'razorpay');
        $this->rzpPdo->execute();

        $layout_id = $this->db->getLastId();

        $this->rzpPdo->prepare("INSERT INTO " . DB_PREFIX . "layout_route SET layout_id = :layout_id, store_id = 0, route = :route");
        $this->rzpPdo->bindParam(':layout_id', (int)$layout_id);
        $this->rzpPdo->bindParam(':route', 'extension/payment/razorpay/subscriptions');
        $this->rzpPdo->execute();

        $this->rzpPdo->prepare("INSERT INTO " . DB_PREFIX . "layout_module SET layout_id = :layout_id, code = :code, position = :position, sort_order = 0 ");
        $this->rzpPdo->bindParam(':layout_id', (int)$layout_id);
        $this->rzpPdo->bindParam(':code', 'category');
        $this->rzpPdo->bindParam(':position', 'column_right');
        $this->rzpPdo->execute();
    }
}
