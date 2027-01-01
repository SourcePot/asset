<?php
/*
* @package asset
* @author Carsten Wallenhauer <admin@datapool.info>
* @copyright 2024 to today Carsten Wallenhauer
* @license https://opensource.org/license/mit MIT
*/

declare(strict_types=1);

namespace SourcePot\Asset;

use DateTimeZone;

final class Rates{

    private const ECB_RATES_URL='https://data-api.ecb.europa.eu/service/data/EXR/D..EUR.SP00.A?format=csvdata&startPeriod={START}&endPeriod={END}';
    private const ECB_TIMEZONE='CET';
    private const ECB_TIMEOUT=10;   // seconds
    // currency names as provided by the ECB for 2020-01-15, they are available without a request to the ECB
    private const CURRENCIES=[
        'EUR'=>'Euro',
        'ARS'=>'Argentine peso/Euro',
        'AUD'=>'Australian dollar/Euro',
        'BGN'=>'Bulgarian lev/Euro',
        'BRL'=>'Brazilian real/Euro',
        'CAD'=>'Canadian dollar/Euro',
        'CHF'=>'Swiss franc/Euro',
        'CNY'=>'Chinese yuan renminbi/Euro',
        'CZK'=>'Czech koruna/Euro',
        'DKK'=>'Danish krone/Euro',
        'DZD'=>'Algerian dinar/Euro',
        'GBP'=>'UK pound sterling/Euro',
        'HKD'=>'Hong Kong dollar/Euro',
        'HRK'=>'Croatian kuna',
        'HUF'=>'Hungarian forint/Euro',
        'IDR'=>'Indonesian rupiah/Euro',
        'ILS'=>'Israeli shekel/Euro',
        'INR'=>'Indian rupee/Euro',
        'ISK'=>'Iceland krona/Euro',
        'JPY'=>'Japanese yen/Euro',
        'KRW'=>'Korean won (Republic)/Euro',
        'MAD'=>'Moroccan dirham/Euro',
        'MXN'=>'Mexican peso/Euro',
        'MYR'=>'Malaysian ringgit/Euro',
        'NOK'=>'Norwegian krone/Euro',
        'NZD'=>'New Zealand dollar/Euro',
        'PHP'=>'Philippine peso/Euro',
        'PLN'=>'Polish zloty/Euro',
        'RON'=>'Romanian leu/Euro',
        'RUB'=>'Russian rouble/Euro',
        'SEK'=>'Swedish krona/Euro',
        'SGD'=>'Singapore dollar/Euro',
        'THB'=>'Thai baht/Euro',
        'TRY'=>'Turkish lira/Euro',
        'TWD'=>'New Taiwan dollar/Euro',
        'USD'=>'US dollar/Euro',
        'ZAR'=>'South African rand/Euro',
    ];
    
    private $oc=[];

    private $currencies=self::CURRENCIES;

    // ECB data already loaded, used by all instances if the data can't be saved as file
    private static $csvCache=[];

    function __construct()
    {
    }

    /**
     * This method loads the Datapool object collection and provides access to all intantiated Datapool classes, e.g. Persistency 
     *
     * @param array $oc Object collection provided when Datapool web-instance is called
     *
     * @return array The object collection
     *
     */
    final public function loadOc($oc):array
    {
        return $this->oc=$oc;
    }

    final public function getCurrencies():array{
        return $this->currencies;
    }

    final public function getRates(\DateTime $dateTime):array
    {
        $rates=['DateTime'=>$dateTime,'EUR'=>1];
        $dateTime->setTimezone(new DateTimeZone(self::ECB_TIMEZONE));
        $dateTimeEarliestStr='1999-01-04 15:00:00';
        $dateTimeCmpStr=$dateTime->format('Y-m-d').' 15:00:00';
        $dateTimeNow=new \DateTime('now',new DateTimeZone(self::ECB_TIMEZONE));
        $dateTimeNowCmpStr=$dateTimeNow->format('Y-m-d H:i:s');
        if ($dateTimeCmpStr>$dateTimeNowCmpStr){
            throw new \Exception('E001: Requested rate is not yet available. Rates will be available past '.$dateTimeCmpStr.' CET.');
        } else if ($dateTime->format('Y-m-d H:i:s')<$dateTimeEarliestStr){
            throw new \Exception('E002: Requested rate is pre-EUR and not available. Rates available from '.$dateTimeEarliestStr.' CET.');
        }
        if (isset($this->oc['SourcePot\Datapool\Foundation\Persistency'])){
            // rate cache connected
            $rates=$this->oc['SourcePot\Datapool\Foundation\Persistency']->get($dateTimeCmpStr);
            if (empty($rates)){
                // add rates to cache
                $rates=$this->getRatesFromECB($dateTime,TRUE);
                $this->oc['SourcePot\Datapool\Foundation\Persistency']->set($dateTimeCmpStr,$rates);
                return $rates;
            } else {
                // rates recovered from cache
                return $rates;
            }
        } else {
            // no rate cache connected
            return $this->getRatesFromECB($dateTime,FALSE);
        }
    }

    final public function getRatesFromECB(\DateTime $dateTime,bool $dontUseLocalCache=FALSE):array
    {
        // get url
        $url=self::ECB_RATES_URL;
        $url=str_replace('{START}',$dateTime->format('Y-m-d'),$url);
        $url=str_replace('{END}',$dateTime->format('Y-m-d'),$url);
        // get rates
        $rates=['DateTime'=>$dateTime,'EUR'=>1];
        $date=$dateTime->format('Y-m-d');
        $ratesFileName=$this->getCacheDir().'/'.$date.'_rates.csv';
        $ratesRaw=[];
        if (isset(self::$csvCache[$date])){
            $ratesRaw=$this->csv2arr(self::$csvCache[$date]);
        } else if (!$dontUseLocalCache && is_file($ratesFileName)){
            $ratesRaw=$this->csv2arr((string)@file_get_contents($ratesFileName));
        }
        if (empty($ratesRaw)){
            $csv=@file_get_contents($url,FALSE,stream_context_create(['http'=>['timeout'=>self::ECB_TIMEOUT]]));
            if ($csv===FALSE){
                throw new \Exception('E005: Failed to receive data from "'.$url.'"');
            } else if (empty($csv)){
                throw new \Exception('E003: No rates available for this date "'.$date.'".');
            }
            $ratesRaw=$this->csv2arr($csv);
            if (empty($ratesRaw)){
                throw new \Exception('E004: Invalid data received from "'.$url.'"');
            }
            if (!$dontUseLocalCache && !$this->saveCacheFile($ratesFileName,$csv)){
                self::$csvCache[$date]=$csv;
            }
        }
        foreach($ratesRaw as $rate){
            $this->currencies[$rate['UNIT']]=str_replace('Euro/','',$rate['TITLE']);
            if (strlen($rate['OBS_VALUE'])===0){
                throw new \Exception('E006: Invalid rate.');
            } else {
                $rates[$rate['UNIT']]=floatval($rate['OBS_VALUE']);
            }
        }
        return $rates;
    }

    private function getCacheDir():string
    {
        $dir=str_replace('\src\php','\src\data',__DIR__);
        if (!is_dir($dir)){@mkdir($dir);}
        return $dir;
    }

    /**
     * Saves the ECB data for later requests. The cache is optional: if the directory is not writable, e.g. because the package
     * was installed by a different user than the web server user, the data is used without saving it.
     *
     * @return bool TRUE if the file was saved
     */
    private function saveCacheFile(string $fileName,string $csv):bool
    {
        if (!is_writable(dirname($fileName))){return FALSE;}
        // other requests must never read an incomplete file
        $tmpFileName=$fileName.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (@file_put_contents($tmpFileName,$csv)!==strlen($csv) || !@rename($tmpFileName,$fileName)){
            @unlink($tmpFileName);
            return FALSE;
        }
        return TRUE;
    }

    /**
     * @return array The rows of the csv-data with the column names as keys or an empty array if the data is invalid
     */
    private function csv2arr(string $csv):array
    {
        $resultArr=[];
        $columns=[];
        $file=fopen('php://memory','r+');
        fwrite($file,$csv);
        rewind($file);
        while (($data=fgetcsv($file,NULL,',','"','\\'))!==FALSE)
        {
            if (empty($columns)){
                $columns=$data;
                if (array_diff(['UNIT','TITLE','OBS_VALUE'],$columns)){break;}
                continue;
            }
            if (count($data)!==count($columns)){
                // incomplete data
                $resultArr=[];
                break;
            }
            $resultArr[]=array_combine($columns,$data);
        }
        fclose($file);
        return $resultArr;
    }

    final public function getRate(\DateTime $dateTime, string $unit='USD',$recursionDepth=0,$requestedDateTime=''):array
    {
        $unit=strtoupper($unit);
        $rate=['dateTime'=>$dateTime,'unit'=>$unit];
        if ($unit==='EUR'){
            $rate['value']=1;
            return $rate;
        }
        try {
            $error='';
            $rates=$this->getRates($dateTime);
        } catch (\Exception $e) {
            $error=$e->getMessage();
        }
        if (empty($error) && $unit==='*'){
            $rates=array_merge($rate,$rates);
            return $rates;
        } else if (empty($error) && isset($rates[$unit])){
            $rate['unit']=$unit;
            $rate['value']=$rates[$unit];
        } else if (empty($error) && !isset($rates[$unit])){
            throw new \Exception('E010: Unit "'.$unit.'"not available within rates.');
        } else if ($recursionDepth>5){
            throw new \Exception('E011: Recursivion depth "'.$recursionDepth.'" above threshold.');
        } else if (strpos($error,'E001: ')===0){
            $requestedDateTime=$dateTime->format('Y-m-d');
            $dateTime=new \DateTime('yesterday');
            $rate=$this->getRate($dateTime,$unit);
            $rate['Warning']='W001: Future "'.$unit.'" rate for "'.$requestedDateTime.'" missing, latest rate dated "'.$dateTime->format('Y-m-d').'" used.';
        } else if (strpos($error,'E002: ')===0){
            $requestedDateTime=$dateTime->format('Y-m-d');
            $dateTime=new \DateTime('1999-01-05 15:00:00');
            $rate=$this->getRate($dateTime,$unit);
            $rate['Warning']='W002: Historic "'.$unit.'" rate for "'.$requestedDateTime.'" missing, earliest rate dated "'.$dateTime->format('Y-m-d').'" used.';
        } else if (strpos($error,'E003: ')===0 || strpos($error,'E006: ')===0){
            $requestedDateTime=$dateTime->format('Y-m-d');
            $dateTime->sub(new \DateInterval('P1D'));
            $rate=$this->getRate($dateTime,$unit,$recursionDepth+1,$requestedDateTime);
            if (empty($rate['Error'])){
                $rate['Warning']='W001: "'.$unit.'" rate for "'.$requestedDateTime.'" missing, rate dated "'.$dateTime->format('Y-m-d').'" used.';
            }
        } else {
            $rate['value']=NULL;
            $rate['Error']=$error;
        }
        return $rate;
    }

}
?>
