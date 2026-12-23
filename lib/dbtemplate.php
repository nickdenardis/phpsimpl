<?php namespace Simpl;

/**
 * DB Template Class
 * Needs to be extended to do anything out of the ordinary
 *
 * @author Nick DeNardis <nick.denardis@gmail.com>
 * @link http://code.google.com/p/phpsimpl/
 */
class DbTemplate extends Form {
    /**
     * @var string
     */
    public $table;
    /**
     * @var string
     */
    public $database;
    /**
     * @var string
     */
    public $primary;
    /**
     * @var string
     */
    public $search;
    /**
     * @var array
     */
    public $results = array();
    /**
     * @var array
     */
    private $join_class = array();
    /**
     * @var array
     */
    private $join_type = array();
    /**
     * @var array
     */
    private $join_on = array();
    /**
     * @var int
     */
    private $multi = 0;
    /**
     * @var string
     */
    private $conditions;
    /**
     * @var string
     */
    private $group_by;
    /**
     * @var \Simpl\DB
     */
    protected $db_link;

    /**
     * DbTemplate Constructor
     *
     * @param string $table Table name
     * @param DB|string $db_link
     * @internal param string $database Database name
     * @return \Simpl\DbTemplate
     */
    public function __construct($table, $db_link){
        $this->table = $table;

        if (is_string($db_link)) {
            global $db;
            $this->db_link = $db;
            $this->database = $db_link;
        } else {
            $this->db_link = $db_link;
            $this->database = $this->db_link->getDatabase();
        }

        // Pull the cache if available
        $cache = $this->Cache('get', 'table_' . $this->table . '.cache.php', '', '1 day');

        // Read the cache if possible
        if (USE_CACHE == true && $cache != ''){
            // Get the cached fields
            $this->fields = unserialize($cache);

            // Recover the primary key
            foreach($this->fields as $name=>$field){
                $field->Set('type', DB::FieldTypeName($field->Get('type')));

                // Set the primary if it is
                $is_primary_flag = defined('MYSQLI_PRI_KEY_FLAG') ? ($field->Get('primary') & MYSQLI_PRI_KEY_FLAG) : 0;
                if ($field->Get('primary') == 1 || $is_primary_flag)
                    $this->primary = $name;
            }
        }else{
            // Get the fields and their properties
            $this->ParseTable();

            // If Use Cache try to save it
            if (USE_CACHE == true)
                $this->Cache('set', 'table_' . $this->table . '.cache.php', $this->fields);
        }

        // Set the local display
        $this->display = $this->GetFields();

        return true;
    }

    /**
     * Get the Item Information
     *
     * @param array $fields Names of all the return fields
     * @param array $conditions Key=>Value to match up an info on
     * @return bool
     */
    public function GetInfo($fields=array(), $conditions=array()){
        $select = '*';

        // If there is conditions
        if (!is_array($conditions))
            $conditions = array($conditions);

        // Require a primary key
        if ($this->GetPrimary() == '' && count($conditions) < 1)
            return false;

        // Figure out what to query on
        if (count($conditions) > 0){
            $extra = $this->buildWhereConditions($conditions);
            if ($extra === false) {
                return false;
            }
        }else{
            $extra = '`' . $this->primary . '` = \'' . $this->db_link->Prepare($this->GetPrimary()) . '\'';
        }

        Debug('GetInfo(), On: ' . $extra . ', Value: ' . $this->GetPrimary());

        // If there is a limiting field
        if (is_array($fields) && count($fields) > 0){
            $selected_fields = array();
            foreach($fields as $field){
                if (is_string($field)){
                    $trimmed = trim($field);
                    if ($this->IsField($trimmed)){
                        $selected_fields[] = '`' . $trimmed . '`';
                    }
                }
            }
            if (count($selected_fields) > 0){
                $select = implode(', ', $selected_fields);
            }
        }

        // Add the rest of the query together
        $query = 'SELECT ' . $select . ' FROM `' . $this->table . '` WHERE ' . $extra . ' LIMIT 1';
        $result = $this->db_link->Query($query, $this->database);

        Debug('GetInfo(), Query: ' . $query);

        // If there is atleast one result
        if ($this->db_link->NumRows($result) == 1){
            Debug('GetInfo(), Item Found');

            // Get the info
            $info = $this->db_link->FetchArray($result);

            // Loop through all the fields and set the values
            foreach($this->fields as $key=>$data){
                if (array_key_exists($key, $info)){
                    Form::SetValue($key, $info[$key]);
                }
            }

            return true;
        }

        Debug('GetInfo(), Item Not Found');
        return false;
    }

    /**
     * Saves class information into the database table
     *
     * @param array $options config values
     * @param string $force (NULL, insert, update)
     * @param array $force_on
     * @return bool
     */
    public function Save($options=array(), $force='', $force_on=array()){
        $info = array();

        // Make sure the data validates
        if ($this->IsError() || !$this->Validate())
            return false;

        // Default rows to always update
        $updater = array('last_updated', 'updated_on');

        // Determine the save type
        if ($force == 'update' || ($force == '' && $this->GetPrimary() != '')){
            $type = 'update';

            $extra = '`' . $this->primary . '` =\'' . $this->db_link->Prepare($this->GetPrimary()) . '\'';

            if (is_array($force_on) && count($force_on) > 0){
                $extra = $this->buildWhereConditions($force_on);
                if ($extra === false) {
                    return false;
                }
            }

            Debug('Save(), Updating Item: ' . get_class($this) . ', On: ' . $extra);
        }else{
            $type = 'insert';
            $extra = '';

            Debug('Save(), Inserting New Item: ' . get_class($this));

            // Add more date fields to update
            array_push($updater, 'date_entered', 'created_on');

            // Automate the display order process
            if (isset($options['display_order']) && is_object($options['display_order']) && $this->IsField('display_order')){
                // Default Display order
                $this->SetValue('display_order', 1);

                // Grab the next display order
                $last_item = $options['display_order']->GetAssoc('display_order', 'display_order','DESC',0,1);
                if (count($last_item) == 1)
                    $this->SetValue('display_order', current($last_item) + 1);

                Debug('Save(), Display Order inserting at: ' . $this->GetValue('display_order'));
            }
        }

        // Set the new dates for updating
        foreach($updater as $key)
            if ($this->IsField($key))
                $this->SetValue($key, date("Y-m-d H:i:s"));

        // Get the values except for the omitted fields
        $fields = $this->GetFields();

        // If there is a specific field list to update
        if (isset($options['fields']) && is_array($options['fields'])){
            // Make sure these fields are always in the list
            $always_updated = array_merge(array($this->primary), $updater);

            // Join the arrays
            $save_fields = array_merge($options['fields'], $always_updated);

            // Filter out any fields not in the table
            $fields = array_intersect($save_fields, $fields);

            Debug('Save(), Updating only these fields: \'' . implode(',', $fields) . '\'');
        }

        // Create the field=>values array for saving
        foreach($fields as $data)
            if ($this->Get('display', $data) >= 0)
                $info[$data] = $this->GetValue($data);

        // Check to see if we can connect
        if ($this->db_link->IsConnected()){
            // Do the Operation
            $this->db_link->Perform($this->table, $info, $type, $extra, $this->database);

            // Grab the ID if inserting and it isn't already set
            if ($type == 'insert' && $this->primary != '' && $this->GetPrimary() == '') {
                $this->SetPrimary($this->db_link->InsertID());
            }

            Debug('Save(), Success Saving Item: ' . get_class($this) . ', Primary Key: ' . $this->GetPrimary());
            return true;
        }else{
            // Create file backup if no databse
            $filename = 'backup_' . $this->table . '_' . date("YmdHis") . '.php';
            $this->Cache('set', $filename, $this);

            // If the file is written we did all we can do for now
            if (is_file(FS_CACHE . $filename)){
                Debug('Save(), Datebase down, saving to: \'' . FS_CACHE . $filename . '\'');

                return true;
            }
        }

        Debug('Save(), Error Saving Item: ' . get_class($this));

        return false;
    }

    /**
     * Insert the date from the object into the database
     * Mainly used for tables without a primary key
     *
     * @param array $options
     * @return bool
     */
    public function Insert($options=array()){
        return $this->db_link->Save($options, 'insert');
    }

    /**
     * Update the data in the table with a condition
     * Mainly used for tables without a primary key
     *
     * @param array $options
     * @param array $conditions
     * @return bool
     */
    public function Update($options=array(), $conditions=array()){
        if (!is_array($conditions))
            $conditions = array($conditions);

        return $this->db_link->Save($options, 'update', $conditions);
    }

    /**
     * Update an individual value in the database
     *
     * @param string $field
     * @param string $value
     * @param array $conditions
     * @return bool
     */
    public function UpdateValue($field, $value, $conditions=array()){
        // Require a valid field
        if (!$this->IsField($field))
            return false;

        // If there is conditions
        if (!is_array($conditions))
            $conditions = array($conditions);

        // Require a primary key
        if ($this->GetPrimary() == '' && count($conditions) < 1)
            return false;

        // Figure out what to update on
        if (count($conditions) > 0){
            $extra = $this->buildWhereConditions($conditions);
            if ($extra === false) {
                return false;
            }
        }else{
            $extra = '`' . $this->primary . '` = \'' . $this->db_link->Prepare($this->GetPrimary()) . '\'';
        }

        Debug('UpdateValue(), Field: ' . $field . ', New Value: ' . $value . ', On: ' . $extra);

        // Do the Operation
        $this->db_link->Perform($this->table, array($field => $value), 'update', $extra, $this->database);

        // Set the new value locally
        $this->SetValue($field, $value);

        return true;
    }

    /**
     * Deletes the record from the database
     *
     * @param array $options config values
     * @param array $conditions
     * @return bool
     */
    public function Delete($options=array(), $conditions=array()){
        // If there is conditions
        if (!is_array($conditions))
            $conditions = array($conditions);

        // Figure out what to delete on
        if (count($conditions) > 0){
            $extra = $this->buildWhereConditions($conditions);
            if ($extra === false) {
                return false;
            }
        }else{
            $extra = '`' . $this->primary . '` = \'' . $this->db_link->Prepare($this->GetPrimary()) . '\'';
        }

        // If we can get the info then we can delete it
        if ($this->GetInfo(NULL, $conditions)){
            Debug('Delete(), Item Found, On: ' . $extra);

            // Remove from display order if needed
            if (isset($options['display_order']) && is_object($options['display_order']))
                while ($this->Move('down', $options)){}

            // Delete the entry
            $query = 'DELETE FROM `' . $this->table . '` WHERE ' . $extra;
            $result = $this->db_link->Query($query, $this->database);

            // Clear the cache
            $this->db_link->ClearCache('clear_query');

            // If it did something the return that everything is gone
            if ($this->db_link->RowsAffected() == 1){
                Debug('Delete(), Success Deleted Item: ' . get_class($this) . ', On: ' . $extra);
                return true;
            }
        }

        Debug('Delete(), No Items Found, On: ' . $extra);

        return false;
    }

    /**
     * Get a List from the Database
     *
     * Returns an array of objects from the Database according to criteria set
     *
     * @param array|\Simpl\An $fields An array of field keys to return
     * @param \Simpl\A|string $order_by A string of a field key to order by (ex. "display_order")
     * @param \Simpl\A|string $sort A string on how to sort the data (ex "ASC" or "DESC")
     * @param \Simpl\An|string $offset An int on where to start returning, used mainly for page numbering
     * @param \Simpl\An|string $limit An int limit on the number of rows to be returned
     * @return array
     */
    public function GetList($fields=array(), $order_by='', $sort='', $offset='', $limit=''){
        $returns = $this->results = array();

        // Push $this into the array
        array_unshift($this->join_class, $this);
        array_unshift($this->join_type, '');
        array_unshift($this->join_on, '');

        // Setup the return fields
        if (!$this->isMultiArray($fields))
        	array_unshift($returns, $fields);
        else
        	$returns = $fields;

        // Initiate all vars
        $where = $search = $join = '';
        $return_parts = array();

        // Loop through all the joined classes
        foreach($this->join_class as $key=>$class){
        	// Get the values of the class
        	$values = $class->GetValues();

        	// Create the filters
        	foreach($values as $name=>$value){
        		$where .= ((string)$value != '')?'`' . $class->database . '`.`' . $class->table . '`.`' . $name . '` ' . (($class->Get('type',$name) == 'string' || $class->Get('type',$name) == 'blob')?'LIKE':'=') . ' \'' . $this->db_link->Prepare($value) . '\' AND ':'';

        		// Create the search
        		$search .= ($class->search != '')?'`' . $class->database . '`.`' . $class->table . '`.`' . $name . '` ' . (($class->Get('type',$name) == 'string' || $class->Get('type',$name) == 'blob')?'LIKE \'%' . $this->db_link->Prepare($class->search) . '%\'':' = \'' . $this->db_link->Prepare($class->search) . '\'') . ' OR ':'';
        	}

            // If there are conditions on the joined class tack them on to the current class conditions
            if ($class->conditions != '' && $class->conditions != $this->conditions) {
                $this->conditions .= (($this->conditions != '')?' AND ':'') . $class->conditions;
            }

        	// Create the return fields
        	$return_parts[] = $this->buildSelectFields($class, isset($returns[$key]) ? $returns[$key] : null);

        	// Create the Joins
        	if ($key > 0)
        		$join .= ' ' . $this->join_type[$key] . ' JOIN `' . $this->join_class[$key]->database . '`.`' . $this->join_class[$key]->table . '` ON (`' . $this->join_class[$key]->database . '`.`' . $this->join_class[$key]->table . '`.' . $this->join_on[$key][0] . ' = `' . $this->database . '`.`' . $this->table . '`.' . $this->join_on[$key][1] . ') ';

        	// Add the search to the where
        	if ($search != '')
        		$where .= '(' . substr($search,0,-4) . ') AND ';

        	// Reset the search
        	$search = '';
        }

        // Special count case
        $is_count = (isset($returns[0]) && $returns[0] === 'count');
        $return = $is_count ? 'count(*) as `count`' : implode(', ', $return_parts);

        $order = '';

        // Get the order
        if (is_array($order_by)){
        	$order_parts = array();
        	foreach($order_by as $key=>$field) {
        		if (!is_string($field)) {
        			continue;
        		}
        		$trimmed = trim($field);
        		if ($trimmed === '' || in_array(strtoupper($trimmed), array('ASC', 'DESC'), true) || !$this->IsField($trimmed)) {
        			continue;
        		}
        		$part = '`' . $this->database . '`.`' . $this->table . '`.`' . $trimmed . '`';
        		if (is_array($sort) && isset($sort[$key])) {
        			$dir = $this->sanitizeSortDirection($sort[$key]);
        			if ($dir !== '') {
        				$part .= ' ' . $dir;
        			}
        		}
        		$order_parts[] = $part;
        	}
        	$order = implode(', ', $order_parts);
        } elseif (is_string($order_by)) {
        	$trimmed = trim($order_by);
        	if ($trimmed !== '' && !in_array(strtoupper($trimmed), array('ASC', 'DESC'), true) && $this->IsField($trimmed)) {
        		$order = '`' . $this->database . '`.`' . $this->table . '`.`' . $trimmed . '`';
        	}
        }

        // Get the sort
        if ($order != '' && !is_array($sort)) {
        	$dir = $this->sanitizeSortDirection($sort);
        	if ($dir !== '') {
        		$order .= ' ' . $dir;
        	}
        }

        $offset = max(0, (int) $offset);
        $limit = max(0, (int) $limit);

        $query = 'SELECT ' . $return . ' FROM `' . $this->database . '`.`' . $this->table . '`';
        $query .= ($join != '')?substr($join,0,-1):'';
        $query .= ($where != '' || $this->conditions != '')?' WHERE ' . (($this->conditions != '')?$where . $this->conditions:substr($where,0,-5)):'';
        $query .= ($this->group_by != '')?' GROUP BY ' . $this->group_by:'';
        $query .= ($order != '')?' ORDER BY ' . $order:'';
        if ($limit > 0) {
        	$query .= ' LIMIT ' . $offset . ', ' . $limit;
        } elseif ($offset > 0) {
        	$query .= ' LIMIT ' . $offset . ', 18446744073709551615';
        }

        // Do the Query
        $result = $this->db_link->Query($query, $this->database);
        Debug('GetList(), Query: ' . $query);

        // Get the results
        if ($is_count){
        	$info = $this->db_link->FetchArray($result);
        	$this->results['count'] = $info['count'];
        }else{
        	while ($info = $this->db_link->FetchArray($result)){
        		if ($this->primary != '')
        			$this->results[$info[$this->primary]] = $info;
        		else
        			$this->results[] = $info;
        	}
        }
        // Pop $this from the array
        array_shift($this->join_class);
        array_shift($this->join_type);
        array_shift($this->join_on);

        return $this->results;
    }

    /**
     * Search the info from the DB
     *
     * Uses a smarter search engine to search through the fields and return certain fields, puts the results in a local $results array
     *
     * @param $keywords A string that we are going to be searching the DB for
     * @param $search_fields An array of the field keys that we are going to be searching through
     * @param $return_fields An array of the field keys that are going to be returned
     * @return int
     */
    public function Search($keywords, $search_fields, $return_fields){
        $returns = array();
        $this->results = array();

        // Validate search fields against schema
        $valid_search_fields = array();
        $raw_search_fields = is_array($search_fields) ? $search_fields : array($search_fields);
        foreach ($raw_search_fields as $field) {
            if (is_string($field)) {
                $trimmed = trim($field);
                if ($trimmed !== '' && $this->IsField($trimmed) && !in_array($trimmed, $valid_search_fields, true)) {
                    $valid_search_fields[] = $trimmed;
                }
            }
        }

        if (count($valid_search_fields) === 0) {
            return 0;
        }

        // Split up the terms
        $terms = search_split_terms($keywords);
        $terms_rx = search_rx_escape_terms($terms);

        // Create list of statements using connection-charset-aware escaping
        $parts = array();
        foreach($terms as $term){
            $term_db = $this->db_link->Prepare('[[:<:]]' . search_escape_rlike($term) . '[[:>:]]');
            foreach($valid_search_fields as $field){
                $parts[] = '`' . $this->database . '`.`' . $this->table . '`.`' . $field . '` RLIKE \'' . $term_db . '\'';
            }
        }

        if (count($parts) === 0) {
            return 0;
        }

        // Push $this into the array
        array_unshift($this->join_class, $this);
        array_unshift($this->join_type, '');
        array_unshift($this->join_on, '');

        // Setup the return fields
        if (!$this->isMultiArray($return_fields))
            array_unshift($returns, $return_fields);
        else
            $returns = $return_fields;

        $parts = '(' . implode(' OR ', $parts) . ')';

        if ($this->conditions != '')
            $parts .= ' AND ' . $this->conditions;

        // Initiate vars
        $join = '';
        $return_parts = array();

        // Loop through all the joined classes
        foreach($this->join_class as $key=>$class){
            // Create the return fields
            $return_parts[] = $this->buildSelectFields($class, isset($returns[$key]) ? $returns[$key] : null);

            // Create the Joins
            if ($key > 0)
                $join .= ' ' . $this->join_type[$key] . ' JOIN `' . $this->join_class[$key]->database . '`.`' . $this->join_class[$key]->table . '` ON (`' . $this->join_class[$key]->database . '`.`' . $this->join_class[$key]->table . '`.' . $this->join_on[$key][0] . ' = `' . $this->database . '`.`' . $this->table . '`.' . $this->join_on[$key][1] . ') ';
        }

        $query = 'SELECT ' . implode(', ', $return_parts) . ' FROM `' . $this->database . '`.`' . $this->table . '`' . $join . ' WHERE ' . $parts;
        $query .= ($this->group_by != '')?' GROUP BY ' . $this->group_by:'';
        $result = $this->db_link->Query($query, $this->database);

        $results = array();
        while($info = $this->db_link->FetchArray($result)){
            $info['score'] = 0;
            foreach($terms_rx as $term_rx){
                foreach($valid_search_fields as $field){
                    $subject = isset($info[$field]) ? (string)$info[$field] : '';
                    $info['score'] += preg_match_all("/$term_rx/i", $subject, $null);
                }
            }
            $results[] = $info;
        }

        // Pop $this from the array
        array_shift($this->join_class);
        array_shift($this->join_type);
        array_shift($this->join_on);

        uasort($results, 'search_sort_results');
        $this->results = $results;

        return count($results);
    }

    /**
     * Get an Associative array
     *
     * @param string $field
     * @param string $order_by field to order by (ex. "display_order")
     * @param string $sort order of sort (ex. "ASC" or "DESC")
     * @param int $offset
     * @param int $limit
     * @return array
     */
    public function GetAssoc($field, $order_by='', $sort='', $offset='', $limit=''){
        $return = array();
        $this->results = array();

        Debug('GetAssoc(), Item: ' . get_class($this) . ', Field: ' . $field);

        // Get the list
        $this->GetList(array($field), $order_by, $sort, $offset, $limit);

        // If there are results returned
        if (is_array($this->results)){
            // Loop through each results
            foreach($this->results as $data){
                if ($this->primary != '')
                    $return[$data[$this->primary]] = $data[$field];
                else
                    $return[] = $data[$field];
            }
        }

        Debug('GetAssoc(), Found: ' . count($return) . ' Items');

        return $return;
    }

    /**
     * Set the conditions to be used for the GetList and Search
     *
     * @param string $conditions (ex. "date_entered LIKE '2007%'")
     * @return bool
     */
    public function SetConditions($conditions){
        // Set the conditions
        $this->conditions = $conditions;

        Debug('SetConditions(), Conditions on ' . get_class($this) . ' Set to: ' . $conditions);

        return true;
    }

    /**
     * Set the group by
     *
     * @param string|array $group_by (ex. "display_order" or array("category_id", "status"))
     * @return bool
     */
    public function SetGroupBy($group_by){
        if ($group_by === null || $group_by === '' || (is_array($group_by) && count($group_by) === 0)) {
            $this->group_by = '';
            Debug('SetGroupBy(), Group By on ' . get_class($this) . ' Cleared');
            return true;
        }

        $columns = is_array($group_by) ? $group_by : (is_string($group_by) ? explode(',', $group_by) : array());
        $valid_columns = array();
        $prefix = '';
        if ($this->database != '' && $this->table != '') {
            $prefix = '`' . $this->database . '`.`' . $this->table . '`.';
        } elseif ($this->table != '') {
            $prefix = '`' . $this->table . '`.';
        }

        foreach ($columns as $col) {
            if (is_string($col)) {
                $trimmed = trim($col);
                if ($trimmed !== '' && $this->IsField($trimmed)) {
                    $quoted = $prefix . '`' . $trimmed . '`';
                    if (!in_array($quoted, $valid_columns, true)) {
                        $valid_columns[] = $quoted;
                    }
                }
            }
        }

        if (count($valid_columns) === 0) {
            $this->group_by = '';
            return false;
        }

        $this->group_by = implode(', ', $valid_columns);

        Debug('SetGroupBy(), Group By on ' . get_class($this) . ' Set to: ' . $this->group_by);

        return true;
    }

    /**
     * Move Item Up or Down in display_order
     *
     * @param string $direction (ex. "up" or "down")
     * @param array $options config values
     * @return bool
     */
    public function Move($direction, $options = array()){
        // Get the Fields
        $fields = $this->GetFields();

        // Loop through each option
        foreach($options as $field=>$class){
            // Check to see if this key is in our fields
            if (in_array($field,$fields) && is_object($class)){
                // Get the option filters
                $filters = $class->GetValues();

                // Create the filter query
                foreach($filters as $filter=>$value){
                    if (isset($value)) {
                        $q_filter .= '`' . $filter . '` = \'' . $this->db_link->Prepare($value) . '\' AND ';
                    }
                }

                // Add the move type
                $q_filter .= '`' . $field . '`' . (($direction == 'up')?'<':'>') . '\'' . $this->db_link->Prepare($this->GetValue($field)) . '\' AND ';

                // Make the query
                $query = 'SELECT `' . $class->primary . '`,`' . $field . '` FROM `' . $this->table . '` WHERE ' . substr($q_filter,0,-4) . ' ORDER BY `' . $field . '` ' . (($direction == 'up')?'DESC ':'ASC ') . 'LIMIT 1';
                $result = $this->db_link->Query($query, $this->database);
                Debug('Move(), Query: ' . $query);

                // If there is a place to move
                if ($this->db_link->NumRows($result) == 1){
                    // Get the new item item
                    $new_order = $this->db_link->FetchArray($result);

                    // Make sure they are not the same numbers
                    if ($new_order[$field] != $this->GetValue($field)){
                        // Update the old one
                        $oldArray = array($field => $this->GetValue($field));
                        $this->db_link->Perform($class->table, $oldArray, 'update', '`' . $class->primary . '`=\'' . $this->db_link->Prepare($new_order[$class->primary]) . '\'');

                        // Update the New one
                        $newArray = array($field => $new_order[$field]);
                        $this->db_link->Perform($this->table, $newArray, 'update', '`' . $this->primary . '`=\'' . $this->db_link->Prepare($this->GetPrimary()) . '\'');

                        // Set the value to this class
                        $this->SetValue($field,$new_order[$field]);

                        return true;
                    }
                }
            }
        }


        return false;
    }

    /**
     * Display Form
     *
     * @param $display array
     * @param $hidden array
     * @param $options array
     * @param $config array
     * @param $omit array
     * @return string
     */
    public function Form($display='', $hidden=array(), $options=array(), $config=array(), $omit=array(), $multi=false){
        // Set the Displays
        $this->SetDisplay($display);
        $this->SetHidden($hidden);
        $this->SetOmit($omit);

        // If this is a mutli form, increment the
        if ($multi) $this->multi++;

        // Start the fieldset
        echo '<fieldset id="table_' . $this->table . (($multi)?'_' . $this->multi:'') . '"><legend>' . ucfirst(str_replace('_',' ',$this->table)) . ' Information</legend>' . "\n";

        // Show the fields
        foreach($this->display as $field)
            $this->fields[$field]->Form((isset($options[$field]))?$options[$field]:'', (isset($config[$field]))?$config[$field]:'', $multi, $this->prefix);

        // End the fieldset
        echo '</fieldset>' . "\n";
    }

    /**
     * Display the Item in Plain Text
     *
     * @param $display An array of field keys that are going to be displayed to the screen
     * @param $display An array of field keys that are going to be displayed to the screen
     * @return null
     */
    public function View($display='', $options = array()){
        // Set the Display
        $this->SetDisplay($display);

        echo '<table width="98%" border="0" cellspacing="0" cellpadding="2" class="item" summary="View Individual Information">';

        // Show the fields
        foreach($this->display as $field)
            $this->fields[$field]->View((isset($options[$field]))?$options[$field]:'');

        echo '</table>';
    }

    /**
     * Display a list of items
     *
     * @param $display An array of field keys that are going to be displayed in the list
     * @param $format A string that will be passed through a sprintf() and use the ID and the String as the first and second parameters
     * @param $options An associtive array with the key being the value for a field if there are output options for that field (ex. array("is_active"=>array("no","yes")))
     * @param $force_check A bool to flag if this function should pull a GetList or not, default it will be in the case a get list has already been done it can be set to false
     * @return NULL
     */
    public function DisplayList($display='',$format=array(),$options=array(),$force_check=true){
        // Setup the Sort Sessions
        $_SESSION[$this->table . '_sort'] = (isset($_GET['sort']) && $_GET['sort'] != '')?$_GET['sort']:(isset($_SESSION[$this->table . '_sort']) ? $_SESSION[$this->table . '_sort'] : '');
        $_SESSION[$this->table . '_order'] = (isset($_GET['order']) && $_GET['order'] != '')?$_GET['order']:(isset($_SESSION[$this->table . '_order']) ? $_SESSION[$this->table . '_order'] : '');

        // Get the list of items if forced
        if ($force_check == true )
            $this->GetList($display, $_SESSION[$this->table . '_sort'], $_SESSION[$this->table . '_order']);

        // Setup the locals
        $count = count($this->results);
        $output = '';

        if ($count > 0){
            // Localize the sorts
            $sort = $_SESSION[$this->table . '_sort'];
            $order = ($_SESSION[$this->table . '_order'] == 'desc')?'asc':'desc';

            // Figure out the formatting
            $find = array('{$item_id}','{$data}');

            // Rearrange the Fields if there is a custom display
            $show = array();
            if(is_array($display)){
                foreach($display as $key=>$field)
                    $show[$field] = ($this->IsField($field))?$this->fields[$field]->Label():ucfirst(str_replace('_',' ',$field));
            }else{
                foreach($this->fields as $key=>$field)
                    $show[$key] = $field->Label();
            }
            $col_count = count($show);

            // Start the table
            $output .= '<table border="0" cellspacing="0" cellpadding="2" width="98%" class="small" summary="List of Records from ' . $this->Output($this->table) . '" id="table_' . $this->Output($this->table) . '">' . "\n";

            // Display the header
            $output .= '<thead><tr>';
            foreach($show as $key=>$column){
                $output .= '<th scope="col" class="col_' . $key .'"><a href="' . $_SERVER['PHP_SELF'] . '?sort=' . $key . '&amp;order=' . $order . '" title="Order by ' . $column . '">';
                $output .= $column;
                if ($sort == $key)
                    $output .= ($order == 'asc')?' &uarr;':' &darr;';
                $output .= '</a></th>';
            }
            $output .= '</tr></thead><tbody>' . "\n";

            // Display each row
            $row = 1;
            foreach($this->results as $key=>$field){
                $output .= '<tr' . ((SIMPL_TABLE_STRIPES != false && $row%2 == 0)?' class="odd"':'') . '>';
                $col = 1;
                foreach($show as $name=>$value){
                    $output .= '<td' . (($col == $col_count)?' class="last"':'') . '>';
                    //$str = stripslashes($field[$name]);
                    $str = $this->Output(isset($field[$name]) ? $field[$name] : '');

                    if (isset($options[$name]) && is_array($options[$name]))
                        $str = isset($options[$name][$str]) ? $options[$name][$str] : '';
                    else if (isset($options[$name]) && function_exists($options[$name])){
                        $func = $options[$name];
                        $str = $func($str);
                    }else if (isset($options[$name]) && $options[$name] == 'move')
                        $str = '<div class="center">' . (($row != 1)?'<a href="?item=' . $field[$this->primary] . '&amp;move=up">&uarr;</a>':'') . (($row != $count)?'<a href="?item=' . $field[$this->primary] . '&amp;move=down">&darr;</a>':'') . '</div>';

                    if (isset($format[$name]) && $format[$name] != ''){
                        $replace = array($field[$this->primary], $str);
                        $str = str_replace($find, $replace, $format[$name]);
                    }

                    $int_options = $this->Get('options', $name);
                    if (is_array($int_options) && isset($int_options[$str]) && $int_options[$str] != '')
                        $str = $int_options[$str];

                    // Make sure the str is not NULL
                    if (strlen($str) == 0)
                        $str = '&nbsp;';

                    $output .= $str . '</td>' . "\n";
                    $col++;
                }

                $output .= '</tr>' . "\n";
                $row++;
            }

            // End the table
            $output .= '</tbody></table>';
        }else{
            $output .= '<p>Currently there are no items, please try again later.</p>' . "\n";
        }

        echo $output;
    }

    /**
     * Set Primary Key Value
     *
     * @param mixed $value
     * @return bool
     */
    public function SetPrimary($value){
        return $this->SetValue($this->primary, $value);
    }

    /**
     * Get Primary Key Value
     *
     * @return mixed
     */
    public function GetPrimary(){
        return $this->GetValue($this->primary);
    }

    /**
     * Set Value of a Field
     *
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    public function SetValue($field, $value){
        // Set the Field Values
        switch($this->Get('type', $field)){
            case 'date':
                if ($value != ''){
                    if($time = strtotime($value))
                        Form::SetValue($field,date("Y-m-d",$time));
                    else
                        Form::SetError($field,'Invalid date (MM/DD/YYYY)');
                }
                break;
            case 'time':
                if ($value != ''){
                    if($time = strtotime($value))
                        Form::SetValue($field,date("H:i",$time));
                    else
                        Form::SetError($field,'Invalid time (HH:MM)');
                }
                break;
            default:
                if (is_array($value))
                    Form::SetValue($field,implode(',', $value));
                else
                    Form::SetValue($field,$value);
                break;
        }

        return true;
    }

    /**
     * Set the Multi count
     *
     * @param int
     * @return bool
     */
    public function SetMultiCount($count){
        // Set this form to the new count
        $this->multi = (int)$count;

        // Set all the fields to the new count
        $fields = $this->GetFields();

        foreach($fields as $field)
            $this->fields[$field]->Set('multi', (int)$count);

        return true;
    }

    /**
     * Display the results in various formats
     *
     * @param string $type
     * @return mixed
     */
    public function Results($type='array'){
        switch($type){
            case 'json':
                // Create the JSON class
                $json = new Json();

                // Encode the Results
                return $json->encode($this->results);
                break;
            case 'array':
            default:
                // Return the raw results
                return $this->results;
                break;
        }

        return 0;
    }

    /**
     * Join this table with another
     *
     * @param class $join_class DbTemplate
     * @param string $join_on field or fields (join_class.field = local_class.field)
     * @param string $type (ex. "INNER" or "LEFT")
     * @return bool
     */
    public function Join($join_class, $join_on, $type='INNER'){
        // Save the state of the joined object
        if (is_object($join_class)){
            $this->join_class[] = $join_class;
            $this->join_type[] = $type;
            $this->join_on[] = (stripos($join_on, '=') !== FALSE)?explode('=', $join_on, 2):array($join_on, $join_on);
            return true;
        }
    }

    /**
     * Export this class's data
     *
     * @param string $type (csv, json, xml, sql)
     * @param array $display
     * @param string $filename
     * @param string $action (return, download)
     * @return bool
     */
    public function Export($type, $display=NULL, $filename=NULL, $action='return'){
        // Create the export object
        $myExport = new Export;

        // Set the filename
        $myExport->SetFilename(($filename != NULL)?$filename:get_class($this));

        // Reset all data going in
        $data = array();
        $i = 0;

        // If display array, reorganize
        if (is_array($display)){
            // Add the first row titles if CSV
            if ($type == 'csv'){
                // Grab the labels
                foreach($display as $field){
                    if ($this->IsField($field))
                        $data[$i][$field] = $this->GetLabel($field);
                    else
                        $data[$i][$field] = $field;
                }
            }
        }else{
            // Default display is all the fields
            $display = $this->GetFields();
        }

        // Grab the data in order of display
        foreach($this->results as $key=>$row){
            $i++;
            foreach($display as $field)
                $data[$i][$field] = stripslashes((string) $row[$field]);
        }

        // Set the display
        if ($type != 'csv')
            $myExport->SetDisplay($display);

        // Set the data
        $myExport->SetData($data);

        // Do requested action
        if ($action == 'return')
            return $myExport->Retrieve($type);
        else
            $myExport->Download($type);

        return false;
    }

    /**
     * Get or Set Cache
     *
     * @param string $action (ex. "get" or "set")
     * @param string $filename
     * @param mixed $data
     * @param string $max_age
     * @return string
     */
    public function Cache($action, $filename, $data='', $max_age=''){
        // Set the full path
        $cache_file = FS_CACHE . $filename;
        $cache = '';

        if ($action == 'get'){
            // Clear the file stats
            clearstatcache();

            if (is_file($cache_file) && $max_age != ''){
                // Make sure $max_age is negitive
                if (is_string($max_age) && substr($max_age, 0 , 1) != '-')
                    $max_age = '-' . $max_age;

                // Make sure $max_age is an INT
                if (!is_int($max_age))
                    $max_age = strtotime($max_age);

                // Test to see if the file is still fresh enough
                if (filemtime($cache_file) >= date($max_age)){
                    $cache = file_get_contents($cache_file);
                }
            }
        }else{
            if (is_writable(FS_CACHE)){
                // Serialize the Fields
                $store = serialize($data);

                //Open and Write the File
                $fp = fopen($cache_file ,"w");
                fwrite($fp,$store);
                fclose($fp);
                chmod ($cache_file, 0777);

                $cache = strlen($store);
            }
        }

        return $cache;
    }

    /**
     * Get the Valid Type of the field
     *
     * @param StdObj $field
     * @return string
     */
    private function ValidType(&$field){
        if (!is_object($field))
            return NULL;

        if ((isset($field->unsigned) && $field->unsigned == 1) || (isset($field->flags) && ($field->flags & MYSQLI_UNSIGNED_FLAG)))
            return 'unsigned';

        if (isset($field->type) && ($field->type === 'real' || in_array($field->type, [MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE, MYSQLI_TYPE_DECIMAL, MYSQLI_TYPE_NEWDECIMAL], true)))
            return 'float';

        if ((isset($field->numeric) && $field->numeric == 1) || (isset($field->flags) && ($field->flags & MYSQLI_NUM_FLAG)))
            return 'int';

        if (isset($field->name) && $field->name == 'email')
            return 'email';

        return NULL;
    }

    /**
     * Parse the table information into an array format
     *
     * @return boolean
     */
    private function ParseTable(){
        // Query for one record
        $result = $this->db_link->Query('SELECT * FROM `' . $this->table . '` LIMIT 1', $this->database, false);

        // Loop through all the fields
        while($field = $this->db_link->FetchField($result)){
            // Set all the field info
            $field_count = count($this->fields);
            $tmpField = new Field(new Validate);
            $tmpField->Set('name', $field->name);
            $tmpField->Set('type', DB::FieldTypeName($field->type));
            $tmpField->Set('length', $this->db_link->FieldLength($result,$field_count));
            $tmpField->Set('validate', $this->ValidType($field));
            $is_primary = (isset($field->primary_key) ? (int)$field->primary_key : (isset($field->flags) && ($field->flags & MYSQLI_PRI_KEY_FLAG) ? 1 : 0));
            $tmpField->Set('primary', $is_primary);
            $tmpField->Set('display', ($field_count+1));

            // Set the primary if it is
            if ($is_primary == 1)
                $this->primary = $field->name;

            // Add the field to the list
            $this->fields[$field->name] = $tmpField;
        }

        if (USE_ENUM == true){
            // Query for the ENUM information
            $result2 = $this->db_link->Query('DESCRIBE ' . $this->table, $this->database, false);

            // Loop through all the fields
            while ($info = $this->db_link->FetchArray($result2)){
                $options = array();
                // Split up the type
                preg_match_all('/\'(.*?)\'/', $info['Type'], $field);

                if (is_array($field[1]) && count($field[1]) > 0){
                    foreach($field[1] as $key=>$value)
                        $options[$value] = $value;

                    $this->SetOption($info['Field'], $options);
                }
            }
        }

        return true;
    }

    /**
     * Build a safe WHERE clause from a list of column names using current field values.
     *
     * @param array $conditions
     * @return string|false
     */
    private function buildWhereConditions($conditions){
        $parts = array();
        foreach ($conditions as $key) {
            if (is_string($key)) {
                $trimmed = trim($key);
                if ($trimmed !== '' && $this->IsField($trimmed)) {
                    $parts[] = '`' . $trimmed . '` = \'' . $this->db_link->Prepare($this->GetValue($trimmed)) . '\'';
                }
            }
        }

        if (count($parts) === 0) {
            return false;
        }

        return implode(' AND ', $parts);
    }

    /**
     * Build a validated, backtick-quoted SELECT field list for a table class.
     *
     * @param DbTemplate $class
     * @param mixed $requested
     * @return string
     */
    private function buildSelectFields($class, $requested){
        $prefix = '`' . $class->database . '`.`' . $class->table . '`';

        if (!is_array($requested) || count($requested) === 0) {
            return $prefix . '.*';
        }

        $valid_fields = array();
        foreach ($requested as $field) {
            if (is_array($field)) {
                foreach ($field as $sub_field) {
                    if (is_string($sub_field)) {
                        $trimmed = trim($sub_field);
                        if ($trimmed !== '' && $class->IsField($trimmed) && !in_array($trimmed, $valid_fields, true)) {
                            $valid_fields[] = $trimmed;
                        }
                    }
                }
            } elseif (is_string($field)) {
                $trimmed = trim($field);
                if ($trimmed !== '' && $class->IsField($trimmed) && !in_array($trimmed, $valid_fields, true)) {
                    $valid_fields[] = $trimmed;
                }
            }
        }

        if (count($valid_fields) === 0) {
            return $prefix . '.*';
        }

        // Require primary key returned when one is defined
        if ($class->primary != '' && $class->IsField($class->primary) && !in_array($class->primary, $valid_fields, true)) {
            array_unshift($valid_fields, $class->primary);
        }

        $quoted = array();
        foreach ($valid_fields as $valid_field) {
            $quoted[] = $prefix . '.`' . $valid_field . '`';
        }

        return implode(', ', $quoted);
    }

    /**
     * Validate and normalize an ORDER BY sort direction.
     *
     * @param mixed $dir
     * @return string
     */
    private function sanitizeSortDirection($dir){
        if (!is_string($dir)) {
            return '';
        }

        $normalized = strtoupper(trim($dir));
        return in_array($normalized, array('ASC', 'DESC'), true) ? $normalized : '';
    }

    /**
     * Checks for multiarray (2 or more levels deep)
     *
     * @param $multiarray Array
     * @return bool
     */
    function isMultiArray($multiarray) {
        if (is_array($multiarray))
            foreach ($multiarray as $array)
                if (is_array($array))
                    return true;
        return false;
    }
}
