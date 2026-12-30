<?php

require_once 'phpMS.php'; 

/**
 * MySensorTCP
 * 
 */
class MySensorMasterTCP extends MySensorMaster {
  private $sock;
  private $buffer = '';
  private $discard = false;
  private $retryAt = 0;

  // Never run the send queue or read from a closed socket.
  function proc(){
    if ($this->sock === null) {
      if (time() < $this->retryAt) return true;
      return $this->connect();
    }
    return parent::proc();
  }
  public $host = "192.168.1.2";
  public $port = "5003";    
  
  function __construct($GId, $host, $port){
    $this->GId = $GId;
    $this->host = $host; 
  	$this->port = $port;	  
  }

  /**
  * connect
  *
  * Connect the socket
  *
  * @return bool
  */
  function connect(){
    $this->disconnect();
    $this->retryAt = time() + 5;
    if (!filter_var($this->port, FILTER_VALIDATE_INT, ['options' => ['min_range'=>1, 'max_range'=>65535]])) {
      $this->AddLog(cLogError, "Invalid TCP port");
      return false;
    }
    $this->AddLog(cLogDebug, "Connecting TCP: '$this->host':$this->port");
      
    // TCP socket
    $this->sock = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);         
    if ($this->sock === false) {
      $this->sock = null;
      return false;
    }
    
    socket_set_block($this->sock);
    
    //socket_set_option($this->sock, SOL_SOCKET, SO_SNDTIMEO, array('sec' => 0, 'usec' => 200000));
    //socket_set_option($this->sock, SOL_SOCKET, SO_RCVTIMEO, array("sec" => 0, "usec" => 250000));		
    socket_set_option($this->sock, SOL_SOCKET, SO_RCVTIMEO, array("sec" => 0, "usec" => 50000));
    socket_set_option($this->sock, SOL_SOCKET, SO_KEEPALIVE, 1);
    
    // Connect the socket
    $result = @socket_connect($this->sock, $this->host, $this->port);
    if ($result === false) {
      $this->AddLog(cLogError, "socket_connect() failed. Reason: ".socket_strerror(socket_last_error($this->sock)));
      $this->disconnect();
      return $result;
    } 

    $this->AddLog(cLogDebug, "Connected");
    
    parent::connect();
    
    return $this->sock !== null;
  }
  
  /**
   * disconnect
   *
   * Disconnect the socket
   */
  function disconnect(){
    if ($this->sock !== null) {
      socket_close($this->sock);
      $this->sock = null;
    }
    $this->buffer = '';
    $this->discard = false;
  }

  function read(){
    if ($this->sock === null) return '';
    // A receive timeout can fall anywhere within a line.
    for ($i = 0; $i < 4096; $i++) {
      $c = @socket_read($this->sock, 1);
      if ($c === false) {
        $error = socket_last_error($this->sock);
        if (in_array($error, [SOCKET_EWOULDBLOCK, SOCKET_ETIMEDOUT, SOCKET_EINTR], true)) {
          return '';
        }
      }
      if ($c === false || $c === '') {
        $this->disconnect();
        return '';
      }
      if ($c === "\n") {
        $line = rtrim($this->buffer, "\r");
        $this->buffer = '';
        $this->discard = false;
        return $line;
      }
      if ($this->discard) continue;
      if (strlen($this->buffer) >= 4096) {
        $this->buffer = '';
        $this->discard = true;
        continue;
      }
      $this->buffer .= $c;
    }
    return '';
  }

  /**
   * Send
   *
   * Send the socket
   */
  function send($nid, $sid, $mtype, $ack, $subtype, $msg, $log = true){
    $data = "$nid;$sid;$mtype;$ack;$subtype;$msg\n";
    if ($this->sock === null) return false;
    $ret = 0;
    while ($ret < strlen($data)) {
      $written = @socket_write($this->sock, substr($data, $ret));
      if (!$written) {
        $this->disconnect();
        return false;
      }
      $ret += $written;
    }
    if ($log)
	  $this->AddLog(cLogDebug, "Send: $data");
    return $ret;
  }
} 
?>
