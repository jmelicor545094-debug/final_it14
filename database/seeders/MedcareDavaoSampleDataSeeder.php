<?php

namespace Database\Seeders;

use App\{DatabaseDialect, Inventory, ItemSku, SampleDataFailure};
use App\Http\Controllers\{InventoryController, ManagementController};
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Date, DB};
use RuntimeException;
use Illuminate\Session\{Store, ArraySessionHandler};

class MedcareDavaoSampleDataSeeder extends Seeder
{
    public const CATEGORIES = 6;
    public const SUPPLIERS = 8;
    public const ITEMS = 40;
    public const TRANSACTIONS = 200;
    public const PURCHASE_ORDERS = 3;
    public const DAYS_BACK = 60;
    public const RANDOM_SEED = 14062026;
    public const MARKER = 'davao_sample_seeded_v1';
    private array $transactionIds = [];
    private array $orderIds = [];
    private array $itemIds = [];
    private CarbonImmutable $anchor;

    public function plan(): array
    {
        self::guardDatabase();
        if (self::CATEGORIES < 3 || self::CATEGORIES > 6 || self::SUPPLIERS < 1 || self::SUPPLIERS > 8
            || self::ITEMS < 6 || self::ITEMS > 40 || self::PURCHASE_ORDERS < 3
            || self::TRANSACTIONS < self::ITEMS + self::PURCHASE_ORDERS + 12 || self::DAYS_BACK < 2) {
            throw new RuntimeException('Unsupported settings: use 3–6 categories, 1–8 suppliers, 6–40 items, at least 3 orders and enough transactions.');
        }
        $plan = ['categories'=>[], 'suppliers'=>[], 'items'=>[], 'new_items'=>[], 'lines'=>[], 'failures'=>[], 'admin'=>null];
        $admins=User::where('role','admin')->orderBy('id')->get();
        $plan['admin']=$admins->firstWhere('active',true)?->id;
        $plan['lines'][]=$plan['admin'] ? '[ADMIN] OK active administrator available'
            : ($admins->isEmpty() ? '[ADMIN] FAILED no user with administrator role' : '[ADMIN] FAILED administrator accounts are inactive');
        if (!$plan['admin']) $plan['failures'][]=end($plan['lines']);
        foreach (['categories'=>array_slice(self::categories(),0,self::CATEGORIES),'suppliers'=>array_slice(self::suppliers(),0,self::SUPPLIERS)] as $table=>$definitions) {
            foreach ($definitions as [$name]) {
                $matches=DatabaseDialect::equal(DB::table($table),'name',$name)->get();
                $plan[$table][$name]=$matches->first()?->id;
                foreach ($matches as $row) $plan['lines'][]='[CONFLICT] '.($matches->count()>1 ? 'FAILED' : 'OK').' '.$table.' '.SampleDataFailure::label($name).' existing id='.$row->id.'; reuse read-only'.(!$row->active ? '; inactive, excluded from generated movements' : '');
                if ($matches->count()>1) {
                    $plan['failures'][]='[CONFLICT] FAILED '.$table.' '.SampleDataFailure::label($name).'; ambiguous match cannot be reused safely';
                }
                if ($table==='categories' && $matches->isEmpty()) {
                    $code=collect(self::categories())->first(fn($c)=>$c[0]===$name)[1];
                    foreach (DatabaseDialect::equal(DB::table('categories'),'category_code',$code)->get() as $row) {
                        $plan['failures'][]='[CONFLICT] FAILED category '.SampleDataFailure::label($name).' code='.$code.' existing id='.$row->id.'; different category owns code';
                    }
                }
            }
        }
        $number=(string)(DB::table('item_sku_sequences')->where('id',1)->value('last_number') ?? 0);
        foreach (array_slice(self::products(),0,self::ITEMS) as [$name,$category]) {
            $matches=DatabaseDialect::equal(DB::table('items'),'name',$name)->get();
            $plan['items'][$name]=$matches->first()?->id;
            if ($matches->isNotEmpty()) {
                foreach ($matches as $row) $plan['lines'][]='[CONFLICT] OK SKIP item '.SampleDataFailure::label($name).' existing id='.$row->id.'; name collision';
                continue;
            }
            $categoryName=self::categories()[$category<self::CATEGORIES ? $category : 0][0];
            $categoryRow=$plan['categories'][$categoryName] ? DB::table('categories')->find($plan['categories'][$categoryName]) : null;
            if ($categoryRow && !$categoryRow->active) {
                $plan['items'][$name]=-1;
                $plan['lines'][]='[CONFLICT] OK SKIP item '.SampleDataFailure::label($name).' category existing id='.$categoryRow->id.'; inactive category';
                continue;
            }
            $code=$categoryRow?->category_code ?? self::categories()[$category<self::CATEGORIES ? $category : 0][1];
            $next=bcadd($number,'1',0);
            $sku='DMC-'.$code.'-'.str_pad($next,6,'0',STR_PAD_LEFT);
            $collision=DatabaseDialect::equal(DB::table('items'),'code',$sku)->first();
            $reservation=DatabaseDialect::equal(DB::table('item_sku_reservations')->where('expires_at','>',now()),'code',$sku)->first();
            if ($collision || $reservation) {
                $plan['items'][$name]=-1;
                $plan['lines'][]='[CONFLICT] OK SKIP item '.SampleDataFailure::label($name).' SKU='.SampleDataFailure::label($sku).' existing id='.($collision?->id ?? $reservation->id).'; SKU collision';
                // Consume this candidate in the read-only plan so another generated
                // item can still receive the next safe candidate.
                $number=$next;
            } else { $number=$next; $plan['new_items'][]=$name; }
        }
        $tracked=collect(array_slice(self::products(),0,self::ITEMS))->filter(fn($p)=>in_array($p[0],array_slice($plan['new_items'],0,-1),true) && $p[4]);
        if (!self::seeded() && (count($plan['new_items'])<6 || $tracked->isEmpty())) $plan['failures'][]='[CONFLICT] FAILED insufficient safe new items: '.count($plan['new_items']).' versus minimum 6, with a stocked expiry-tracked item required';
        foreach (['item_sku_sequences','adjustment_reference_sequences'] as $table) {
            if (!DB::table($table)->where('id',1)->exists()) $plan['failures'][]='[DB] FAILED missing '.$table.' singleton id=1';
        }
        if (!collect($plan['suppliers'])->contains(fn($id)=>$id===null || (bool)DB::table('suppliers')->where('id',$id)->value('active'))) $plan['failures'][]='[CONFLICT] FAILED active sample supplier count: 0 versus minimum 1';
        $plan['lines'][]=$plan['failures'] ? '[CONFLICT] FAILED catalog safety checks' : '[CONFLICT] OK catalog safety checks';
        $legacy=$this->inspectIntegrity(null,[]);
        foreach ($legacy as $line) $plan['lines'][]=str_replace('[INTEGRITY] FAILED','[INTEGRITY] WARNING unrelated existing data',$line);
        $plan['lines'][]='[INTEGRITY] OK strict scope is new sample records only';
        $plan['lines']=array_values(array_unique(array_merge($plan['lines'],$plan['failures'])));
        return $plan;
    }

    private function named(string $table, string $name): ?object
    {
        $matches = DatabaseDialect::equal(DB::table($table),'name',$name)->get();
        if ($matches->count()>1) throw new SampleDataFailure(['[CONFLICT] FAILED catalog became ambiguous during generation']);
        return $matches->first();
    }

    private function request(array $data): Request
    {
        $request = Request::create('/sample-data','POST',$data);
        $request->setUserResolver(fn () => Auth::user());
        $request->setLaravelSession(new Store('sample-data',new ArraySessionHandler(120)));
        return $request;
    }

    private function movement(string $type, array $data, ?int $order = null): int
    {
        $controller = app(InventoryController::class);
        $response = $order === null
            ? $controller->post($this->request($data),app(Inventory::class),$type)
            : $controller->receive($this->request($data),app(Inventory::class),$order);
        $id = (int) basename(parse_url($response->getTargetUrl(),PHP_URL_PATH));
        if (!$id) throw new SampleDataFailure(['[INTEGRITY] FAILED application response transaction id: 0 versus minimum 1']);
        $this->transactionIds[]=$id;
        return $id;
    }

    private function clock(int $position): void
    {
        $start=$this->anchor->startOfDay()->subDays(self::DAYS_BACK-1);
        $seconds=$this->anchor->getTimestamp()-$start->getTimestamp();
        Date::setTestNow($start->addSeconds(intdiv($seconds*$position,max(1,self::TRANSACTIONS-1))));
    }

    private function receipt(array $product, int $supplier, int $number, bool $expired=false): int
    {
        $lines=[];
        $count=$expired ? 1 : 1+($number%3);
        for ($batch=0;$batch<$count;$batch++) {
            // Expiry is relative to the final Manila day, not the historical receipt day.
            $days=$expired ? -1 : ($batch===0 && $number%4===0 ? 1 : 180+$number%180+$batch*30);
            $lines[]=['item_id'=>$product['id'],'quantity'=>$expired ? 5 : 30,
                'unit_cost'=>bcadd($product['cost'],bcmul((string)($number%3),'0.25',2),2),
                'lot'=>sprintf('DMC-DEMO-%03d-%d',$number,$batch),
                'expiry_date'=>$product['tracked'] ? $this->anchor->addDays($days)->toDateString() : null];
        }
        return $this->movement('in',['posted_on'=>Inventory::today(),'supplier_id'=>$supplier,
            'notes'=>'Fictional Davao demonstration receipt; keep goods cool and dry.','lines'=>$lines]);
    }

    public function generate(): array
    {
        self::guardDatabase();
        $oldUser=Auth::user(); $oldClock=Date::getTestNow();
        $this->anchor=CarbonImmutable::instance(now('Asia/Manila'));
        try {
            return DB::transaction(function () {
                // Existing infrastructure singleton serializes this generator and app SKU creation.
                if (!DB::table('item_sku_sequences')->where('id',1)->lockForUpdate()->first()) {
                    throw new SampleDataFailure(['[DB] FAILED missing item_sku_sequences singleton id=1']);
                }
                if (self::seeded()) return ['already_seeded'=>true];
                $plan=$this->plan();
                if ($plan['failures']) throw new SampleDataFailure($plan['lines']);
                $admin=User::find($plan['admin']);
                if (!$admin) throw new SampleDataFailure(['[ADMIN] FAILED active administrator no longer available']);
                Auth::setUser($admin);
                $this->transactionIds=$this->orderIds=$this->itemIds=[];
                $this->clock(0);
                $catalog=app(ManagementController::class);
                foreach (array_slice(self::categories(),0,self::CATEGORIES) as [$name,$code]) {
                    if ($plan['categories'][$name]===null) {
                        $catalog->saveCatalog($this->request(['name'=>$name,'active'=>1,'category_code'=>$code,
                            'description'=>'Generic fictional demonstration category.']),app(ItemSku::class),'categories');
                    }
                }
                $suppliers=[];
                foreach (array_slice(self::suppliers(),0,self::SUPPLIERS) as $i=>[$name,$district,$street]) {
                    if ($plan['suppliers'][$name]===null) {
                        $catalog->saveCatalog($this->request(['name'=>$name,'active'=>1,'contact_person'=>'Fictional Demo Supply Desk',
                            'phone'=>sprintf('(082) 555-01%02d',$i),'email'=>'demo-supply-'.($i+1).'@example.com',
                            'address'=>($i+11).' '.$street.', '.$district.', Davao City, Davao del Sur 8000',
                            'delivery_schedule'=>['Monday and Thursday','Tuesday and Friday',null][$i%3]]),app(ItemSku::class),'suppliers');
                    }
                    $supplier=$this->named('suppliers',$name);
                    if (!$supplier->active) continue;
                    $suppliers[]=$supplier->id;
                }
                $products=[];
                foreach (array_slice(self::products(),0,self::ITEMS) as $i=>[$name,$category,$unit,$cost,$tracked]) {
                    if ($plan['items'][$name]!==null) continue; // Never post against pre-existing items/batches.
                    $category=$this->named('categories',self::categories()[$category<self::CATEGORIES ? $category : 0][0]);
                    $catalog->saveCatalog($this->request(['name'=>$name,'active'=>1,'category_id'=>$category->id,
                        'unit'=>$unit,'reorder_level'=>count($products)<3 ? 200 : 10,'expiry_tracked'=>(int)$tracked,'batch_tracked'=>1,
                        'description'=>'Fictional Davao demonstration inventory; generic unbranded product.']),app(ItemSku::class),'items');
                    $id=$this->named('items',$name)->id;
                    $this->itemIds[]=$id;
                    $products[]=['id'=>$id,'cost'=>$cost,'tracked'=>$tracked];
                }
                if (count($products)<6 || !collect($products)->contains('tracked',true)) {
                    throw new SampleDataFailure(['[CONFLICT] FAILED need six new items including an expiry-tracked item']);
                }
                // The last newly created item is the sole sample out-of-stock case.
                $zero=array_pop($products);
                $tracked=collect($products)->firstWhere('tracked',true);
                if (!$tracked) throw new SampleDataFailure(['[CONFLICT] FAILED need an expiry-tracked stocked item']);
                foreach ($products as $i=>$product) {
                    $this->clock(count($this->transactionIds));
                    $this->receipt($product,$suppliers[$i%count($suppliers)],$i);
                }
                $this->clock(count($this->transactionIds));
                $this->receipt($tracked,$suppliers[0],900,true);
                for ($i=0;$i<self::PURCHASE_ORDERS;$i++) {
                    $this->clock(count($this->transactionIds));
                    $product=$products[3+($i%(count($products)-3))];
                    $controller=app(InventoryController::class);
                    $response=$controller->saveOrder($this->request(['supplier_id'=>$suppliers[$i%count($suppliers)],
                        'notes'=>'Fictional Davao supply replenishment draft.','lines'=>[['item_id'=>$product['id'],'quantity'=>12]]]));
                    $order=(int)basename(parse_url($response->getTargetUrl(),PHP_URL_PATH));
                    $this->orderIds[]=$order;
                    $controller->orderStatus($this->request(['status'=>'ordered']),$order);
                    if ($i%3!==0) {
                        $this->movement('in',['posted_on'=>Inventory::today(),'notes'=>'Fictional partial delivery: remaining cartons follow on the next trip.',
                            'lines'=>[['item_id'=>$product['id'],'quantity'=>$i%3===1 ? 6 : 12,'unit_cost'=>$product['cost'],
                                'lot'=>'DMC-DEMO-PO-'.($i+1),'expiry_date'=>$product['tracked'] ? $this->anchor->addDays(240)->toDateString() : null]]],$order);
                    }
                }
                // Fill to target minus three adjustments and two reversals, with deterministic arithmetic.
                $random=new \Random\Randomizer(new \Random\Engine\Mt19937(self::RANDOM_SEED));
                $issues=[];
                while (count($this->transactionIds)<self::TRANSACTIONS-5) {
                    $position=count($this->transactionIds); $this->clock($position);
                    $product=$products[$random->getInt(3,count($products)-1)];
                    $available=(int)Inventory::stock()->where('i.id',$product['id'])->value('available');
                    if ($position%5===0 || $available<6) {
                        $this->receipt($product,$suppliers[$position%count($suppliers)],$position+1000);
                    } else {
                        $issues[]=$this->movement('out',['posted_on'=>Inventory::today(),
                            'requester'=>self::recipients()[$position%count(self::recipients())],
                            'notes'=>'Fictional community supply release.','lines'=>[['item_id'=>$product['id'],'quantity'=>min(3,$available)]]]);
                    }
                }
                if (count($issues)<2) throw new SampleDataFailure(['[SETTINGS] FAILED fewer than two issues available for reversals']);
                foreach (['damaged','physical_count','expired'] as $reason) {
                    $this->clock(count($this->transactionIds));
                    $query=DB::table('stock_batches')->whereIn('item_id',$this->itemIds)->where('remaining','>',1);
                    $batch=$reason==='expired' ? $query->where('lot','DMC-DEMO-900-0')->first()
                        : $query->where(fn($q)=>$q->whereNull('expiry_date')->orWhere('expiry_date','>',$this->anchor->toDateString()))->orderBy('id')->first();
                    $controller=app(InventoryController::class);
                    $review=$controller->adjust($this->request(['batch_id'=>$batch->id,'quantity'=>1,'direction'=>'decrease',
                        'reason'=>$reason,'notes'=>['damaged'=>'Damaged outer packaging observed during shelf check.',
                            'physical_count'=>'One unit discrepancy verified by the demo supply desk.',
                            'expired'=>'One expired unit disposed of during the fictional stock review.'][$reason]]),app(Inventory::class));
                    $response=$controller->adjust($this->request(['confirmation'=>$review->getData()['confirmation']]),app(Inventory::class));
                    $this->transactionIds[]=(int)basename(parse_url($response->getTargetUrl(),PHP_URL_PATH));
                }
                foreach (array_slice($issues,-2) as $original) {
                    $this->clock(count($this->transactionIds));
                    $response=app(InventoryController::class)->reverse($this->request(['reason'=>'Fictional issue cancelled before collection; units returned.']),app(Inventory::class),$original);
                    $this->transactionIds[]=(int)basename(parse_url($response->getTargetUrl(),PHP_URL_PATH));
                }
                Date::setTestNow($this->anchor);
                $this->integrity($this->transactionIds);
                Inventory::audit(self::MARKER,'sample_data',null,['name'=>'Fictional Davao sample data completed',
                    'item_ids'=>$this->itemIds,'transaction_ids'=>$this->transactionIds,'order_ids'=>$this->orderIds,
                    'selected_items'=>array_keys($plan['items']),'out_of_stock_item'=>$zero['id'],'seed'=>self::RANDOM_SEED]);
                return ['already_seeded'=>false,'integrity'=>$this->integrity($this->transactionIds),'transactions'=>count($this->transactionIds),'new_items'=>count($this->itemIds)];
            });
        } finally {
            Date::setTestNow($oldClock);
            $oldUser ? Auth::setUser($oldUser) : Auth::forgetUser();
        }
    }

    public function inspectIntegrity(?array $itemIds, array $transactionIds): array
    {
        $errors=[]; $sum='0.000000'; $reported='0.000000';
        $query=Inventory::stock();
        $marker=DB::table('activity_logs')->where('action',self::MARKER)->first();
        $saved=json_decode($marker->details ?? '{}',true);
        if ($itemIds!==null) $query->whereIn('i.id',$itemIds);
        else $query->whereNotIn('i.id',$saved['item_ids'] ?? []);
        foreach ($query->get() as $item) {
            $label=SampleDataFailure::label($item->code ?: $item->name);
            $batches=DB::table('stock_batches')->where('item_id',$item->id)->get();
            $balance=(int)$batches->sum('remaining');
            $check=function(string $name, string|int $left, string|int $right, bool $ok) use (&$errors,$label) {
                if (!$ok) $errors[]='[INTEGRITY] FAILED '.$label.' '.$name.': '.$left.' versus '.$right;
            };
            $check('On hand / batch sum',(int)$item->on_hand,$balance,(int)$item->on_hand===$balance);
            foreach ($batches as $batch) {
                $check('batch '.$batch->id.' nonnegative',(int)$batch->remaining,0,(int)$batch->remaining>=0);
                $ledger=(int)DB::table('transaction_lines')->where('stock_batch_id',$batch->id)->sum('quantity');
                $check('batch '.$batch->id.' balance / ledger',(int)$batch->remaining,$ledger,(int)$batch->remaining===$ledger);
            }
            $check('Available / On hand',(int)$item->available,$balance,(int)$item->available>=0 && (int)$item->available<=$balance);
            $value=bcmul((string)$balance,(string)$item->average_cost,6);
            $check('item value / calculated value',(string)$item->value,$value,bccomp((string)$item->value,$value,6)===0);
            $sum=bcadd($sum,$value,6); $reported=bcadd($reported,(string)$item->value,6);
        }
        if (bccomp($sum,$reported,6)!==0) $errors[]='[INTEGRITY] FAILED sample total value: '.$reported.' versus '.$sum;
        $transactions=DB::table('inventory_transactions');
        if ($itemIds!==null) $transactions->whereIn('id',$transactionIds);
        else $transactions->whereNotIn('id',$saved['transaction_ids'] ?? []);
        foreach ($transactions->get(['id','type','reference']) as $transaction) {
            $audits=DB::table('activity_logs')->where('subject','inventory_transactions')->where('subject_id',$transaction->id)->where('action','stock_'.$transaction->type)->count();
            if (!$audits) $errors[]='[INTEGRITY] FAILED transaction '.$transaction->id.' audit count: 0 versus minimum 1';
            $copies=DB::table('inventory_transactions')->where('reference',$transaction->reference)->count();
            if ($copies!==1) $errors[]='[INTEGRITY] FAILED transaction '.$transaction->id.' reference count: '.$copies.' versus 1';
        }
        return $errors;
    }

    public function integrity(array $transactionIds=[]): array
    {
        $ids=$this->itemIds;
        $orders=$this->orderIds;
        if (!$ids) {
            $marker=DB::table('activity_logs')->where('action',self::MARKER)->first();
            $details=json_decode($marker->details ?? '{}',true);
            $ids=$details['item_ids'] ?? [];
            $transactionIds=$details['transaction_ids'] ?? $transactionIds;
            $orders=$details['order_ids'] ?? [];
        }
        $errors=$this->inspectIntegrity($ids,$transactionIds);
        if ($ids && count($transactionIds)!==self::TRANSACTIONS) $errors[]='[INTEGRITY] FAILED sample movement count: '.count($transactionIds).' versus '.self::TRANSACTIONS;
        foreach (DB::table('purchase_orders')->whereIn('id',$orders)->get(['id','reference']) as $order) {
            $count=DB::table('purchase_orders')->where('reference',$order->reference)->count();
            if ($count!==1) $errors[]='[INTEGRITY] FAILED order '.$order->id.' reference count: '.$count.' versus 1';
        }
        if ($errors) throw new SampleDataFailure($errors);
        $counts=[];
        foreach (['categories','suppliers','items','stock_batches','inventory_transactions','transaction_lines',
            'purchase_orders','purchase_order_lines','activity_logs','users'] as $table) $counts[$table]=DB::table($table)->count();
        return ['counts'=>$counts,'checks'=>'PASS: sample balances, availability, item/total valuation, audit coverage, unique references'];
    }

    public static function categories(): array
    {
        return [
            ['Medical consumables', 'MC'], ['Clinical equipment', 'CE'],
            ['Personal protective equipment', 'PPE'], ['Diagnostics and test kits', 'DTK'],
            ['Wound care and first aid', 'WCFA'], ['Mobility and home care', 'MHC'],
        ];
    }

    public static function suppliers(): array
    {
        // Fictional companies and streets; districts/localities are real geographic labels.
        return [
            ['Demo Amihan Crate Trading', 'Buhangin', 'Imaginary Crate Street'],
            ['Demo Habagat Parcel Trading', 'Talomo', 'Fictional Parcel Lane'],
            ['Demo Sidlak Bundle Trading', 'Toril', 'Imaginary Bundle Street'],
            ['Demo Banay Kit Trading', 'Matina', 'Fictional Kit Lane'],
            ['Demo Hapsay Carton Trading', 'Agdao', 'Imaginary Carton Street'],
            ['Demo Luntian Pack Trading', 'Lanang', 'Fictional Pack Lane'],
            ['Demo Salumay Supply Trading', 'Tugbok', 'Imaginary Supply Street'],
            ['Demo Mahinay Stock Trading', 'Calinan', 'Fictional Stock Lane'],
        ];
    }

    public static function recipients(): array
    {
        return [
            'Matina Demo Outreach Unit', 'Toril Demo Supply Unit',
            'Buhangin Demo Community Unit', 'Talomo Demo Outpatient Unit',
            'Lanang Demo Mobile Care Unit', 'Bajada Demo Dental Support Unit',
            'Agdao Demo First Aid Unit', 'Catalunan Grande Demo Home Care Unit',
            'Tugbok Demo Outreach Unit', 'Calinan Demo Supply Unit',
            'Ecoland Demo Care Support Unit', 'Poblacion District Demo Outreach Unit',
        ];
    }

    public static function products(): array
    {
        // name, category index, unit, PHP acquisition cost, expiry tracked
        return [
            ['Surgical gauze rolls',4,'roll','95.00',true],
            ['Adhesive plaster rolls',4,'roll','48.50',true],
            ['Sterile cotton packs',4,'pack','65.00',true],
            ['70% ethyl alcohol',0,'bottle','85.00',true],
            ['Povidone-iodine solution',0,'bottle','120.00',true],
            ['Disposable syringes',0,'box','240.00',true],
            ['IV administration sets',0,'piece','32.00',true],
            ['Oral rehydration salts',0,'pack','18.00',true],
            ['Nebulizer masks',0,'piece','75.00',true],
            ['Surgical masks',2,'box','110.00',true],
            ['N95 respirators',2,'box','450.00',true],
            ['Nitrile examination gloves',2,'box','320.00',true],
            ['Face shields',2,'piece','55.00',false],
            ['Isolation gowns',2,'piece','95.00',true],
            ['Digital thermometers',1,'piece','280.00',false],
            ['Pulse oximeters',1,'piece','650.00',false],
            ['Blood glucose strips',3,'box','780.00',true],
            ['Rapid antigen test kits',3,'kit','140.00',true],
            ['Dengue NS1 rapid test kits',3,'kit','320.00',true],
            ['Manual blood pressure cuffs',1,'set','950.00',false],
            ['Digital BP monitors',1,'set','1650.00',false],
            ['Stethoscopes',1,'piece','480.00',false],
            ['Nebulizers',1,'set','1850.00',false],
            ['Wheelchairs',5,'piece','6200.00',false],
            ['Crutches',5,'pair','1100.00',false],
            ['Walking canes',5,'piece','450.00',false],
            ['Elastic bandages',4,'roll','45.00',true],
            ['Sterile dressing pads',4,'pack','90.00',true],
            ['Medical adhesive tape',4,'roll','38.00',true],
            ['Disposable shoe covers',2,'pair','12.00',true],
            ['Disposable head covers',2,'pack','70.00',true],
            ['Safety goggles',2,'piece','130.00',false],
            ['Specimen containers',0,'piece','15.00',true],
            ['Urine reagent strips',3,'box','380.00',true],
            ['Sterile lancets',3,'box','150.00',true],
            ['Examination tongue depressors',0,'box','85.00',true],
            ['First aid dressing kits',4,'kit','250.00',true],
            ['Reusable cold packs',5,'piece','160.00',false],
            ['Stainless steel dressing trays',1,'piece','350.00',false],
            ['Walking frames',5,'piece','2100.00',false],
        ];
    }

    public static function seeded(): bool
    {
        return DB::table('activity_logs')->where('action', self::MARKER)->exists();
    }

    public static function guardDatabase(): void
    {
        $connection = DB::connection();
        $configured = $connection->getDatabaseName();
        $actual = DatabaseDialect::databaseName($connection);
        if ($configured !== $actual || !in_array($connection->getDriverName(), ['mysql','mariadb','pgsql'], true)) {
            throw new SampleDataFailure(['[DB] FAILED configured and actual database identity or driver do not match']);
        }
        if (str_ends_with(strtolower($actual), '_test') && !(app()->runningUnitTests() && defined('PHPUNIT_COMPOSER_INSTALL'))) {
            throw new SampleDataFailure(['[DB] FAILED _test database refused outside PHPUnit']);
        }
    }

    // Direct db:seed is deliberately non-writing. The guarded command owns --force.
    public function run(): void
    {
        $this->command?->warn('Dry run only. Use medcare:seed-sample-data --force to write.');
    }
}
