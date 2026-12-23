<?php

namespace App\Http\Controllers\api\cashier\make_order;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Http\Requests\customer\order\OrderRequest;
use App\Http\Requests\cashier\DineinSplitRequest;
use App\Http\Requests\cashier\DineinItemRequest;
use App\Http\Requests\cashier\DineinOrderRequest;
use App\Http\Requests\cashier\TakawayRequest;
use App\Http\Requests\cashier\DeliveryRequest;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductResource;
use App\Mail\CashierLimitExceeded;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;
use Illuminate\Support\Arr;
// ____________________________________________________
use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector; // Windows only
// ____________________________________________________

use App\Events\PrintOrder;
 
use App\Models\ServiceFees;
use App\Models\TablePeople;
use App\Models\Address;
use App\Models\Order;
use App\Models\CompanyInfo;
use App\Models\UserDue;
use App\Models\Kitchen;
use App\Models\KitchenOrder;  
use App\Models\OrderCart;
use App\Models\OrderDetail;
use App\Models\ProductSale;
use App\Models\Product;
use App\Models\ExcludeProduct;
use App\Models\ExtraProduct;
use App\Models\CaptainOrder;
use App\Models\Addon;
use App\Models\VariationProduct;
use App\Models\OptionProduct;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\PaymentMethodAuto;
use App\Models\Category;
use App\Models\Setting;
use App\Models\BranchOff;
use App\Services\ShiftService;
use App\Models\Branch;
use App\Models\CafeLocation;
use App\Models\CafeTable;
use App\Models\TimeSittings;
use App\Models\OrderFinancial;
use App\Models\CashierBalance;
use App\Models\CashierShift;
use App\Models\CashierMan;
use App\Models\Bundle;
use App\Models\Delivery;
use App\Models\DiscountModule;
use App\Models\CheckoutRequest;// dicount_id
use App\Models\FinantiolAcounting;
use App\Models\DiscountEmail;
use App\Models\GroupProduct;
use App\Models\TaxModule; 
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;

use App\trait\image;
use App\trait\PlaceOrder;
use App\trait\PaymentPaymob;
use App\trait\POS;
use App\trait\Recipe;

class CashierMakeOrderController extends Controller
{
    public function __construct(private Order $order, private OrderDetail $order_details,
    private ProductSale $product_sales, private Product $products, private ExcludeProduct $excludes,
    private ExtraProduct $extras, private Addon $addons, private VariationProduct $variation,
    private OptionProduct $options, private PaymentMethod $paymentMethod, private User $user,
    private PaymentMethodAuto $payment_method_auto,private Setting $settings,
    private Category $category, private BranchOff $branch_off, private CafeTable $cafe_table,
    private CafeLocation $cafe_location, private OrderCart $order_cart,
    private TimeSittings $TimeSittings, private OrderFinancial $financial,
    private Kitchen $kitchen, private KitchenOrder $kitchen_order,
    private Delivery $delivery, private CashierBalance $cashier_balance,
    private CashierMan $cashier_man, private UserDue $user_due,
    private DiscountModule $discount_module, private FinantiolAcounting $financial_account,
    private CheckoutRequest $checkout_request_query, private GroupProduct $group_products,
    private CompanyInfo $company_info, private TaxModule $tax_module){}
    use image;
    use PlaceOrder;
    use PaymentPaymob;
    use POS;
    use Recipe; 

    public function table_lists(){
        $cafe_tables = $this->cafe_table
        ->where("status", 1)
        ->get()
        ->map(function($item){
            return [
                "id" => $item->id,
                "table_number" => $item->table_number,
                "captain_id" => $item->captain_id,
                "captain_name" => $item?->captain?->name ?? null,
            ];
        });
        $captain_order = CaptainOrder::
        where("status", 1)
        ->get()
        ->map(function($item){
            return [
                "id" => $item->id,
                "name" => $item->name,
                "phone" => $item->phone,
                "user_name" => $item->user_name,
            ];
        });

        return response()->json([
            "cafe_tables" => $cafe_tables,
            "captain_order" => $captain_order,
        ]);
    }

    public function assign_table_captain(Request $request){
        
        $validator = Validator::make($request->all(), [
            'captain_id' => 'required|exists:captain_orders,id',
            'table_id' => 'required|exists:cafe_tables,id',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        $tables_ids = $this->cafe_table
        ->where('id', $request->table_id)
        ->update([
            "captain_id" => $request->captain_id,
        ]);

        return response()->json([
            "success" => "You assign captain order success"
        ]);
    }

    public function status_lists(){ 
        $take_away_status = ['watting', 'preparing', 'preparation', 'done', 'pick_up'];
        $delivery_status = ['watting', 'preparing','done', 'preparation', 'ready_for_delivery','out_for_delivery','delivered','returned'];
        $dine_in_status = ['watting', 'preparing', 'done', 'pick_up'];

        return response()->json([
            "take_away_status" => $take_away_status,
            "delivery_status" => $delivery_status,
            "dine_in_status" => $dine_in_status,
        ]);
    }

    public function list_due_users(Request $request){
        $users =$this->user
        ->where("due_status", 1)
        ->where("status", 1)
        ->get()
        ->select("phone", "name", "can_debit", "phone_2", "id");

        return response()->json([
            "users" => $users
        ]);
    }

    public function pos_orders(Request $request){
        // /cashier/orders
        
        $time_sittings = $this->TimeSittings 
        ->get();
        if ($time_sittings->count() > 0) {
            $from = $time_sittings[0]->from;
            $end = date('Y-m-d') . ' ' . $time_sittings[$time_sittings->count() - 1]->from;
            $hours = $time_sittings[$time_sittings->count() - 1]->hours;
            $minutes = $time_sittings[$time_sittings->count() - 1]->minutes;
            $from = date('Y-m-d') . ' ' . $from;
            $start = Carbon::parse($from);
            $end = Carbon::parse($end);
			$end = Carbon::parse($end)->addHours($hours)->addMinutes($minutes);
            if ($start >= $end) {
                $end = $end->addDay();
            }
			if($start >= now()){
                $start = $start->subDay();
			}

            // if ($start > $end) {
            //     $end = Carbon::parse($from)->addHours($hours)->subDay();
            // }
            // else{
            //     $end = Carbon::parse($from)->addHours(intval($hours));
            // } format('Y-m-d H:i:s')
        } else {
            $start = Carbon::parse(date('Y-m-d') . ' 00:00:00');
            $end = Carbon::parse(date('Y-m-d') . ' 23:59:59');
        } 

        $all_orders = $this->order
        ->select('id', 'date', 'user_id', 'branch_id', 'amount',
        'order_status', 'order_type', 'payment_status', 'total_tax', 'total_discount',
        'created_at', 'updated_at', 'pos', 'delivery_id', 'address_id',
        'notes', 'coupon_discount', 'order_number', 'payment_method_id', 'service_fees',
        'status', 'points', 'rejected_reason', 'transaction_id', 'module_order_number', "delivery_fees")
        ->where('cashier_man_id', $request->user()->id)
        ->orderByDesc("created_at")
        ->whereBetween('created_at', [$start, $end])
        ->where('order_active', 1)
        ->get()
        ->map(function($item){
            $item->order_number = $item->order_number ?? ($item->id - app("first_order_today"));
            return $item;
        });
        $delivery_order = $this->order
        ->select('id', 'date', 'user_id', 'branch_id', 'amount', 'service_fees',
        'order_status', 'order_type', 'payment_status', 'total_tax', 'total_discount',
        'created_at', 'updated_at', 'pos', 'delivery_id', 'address_id',
        'notes', 'coupon_discount', 'order_number', 'payment_method_id', 
        'status', 'points', 'rejected_reason', 'transaction_id', 'module_order_number', "delivery_fees")
        ->orderByDesc("created_at")
        ->where('cashier_man_id', $request->user()->id)
        ->where('order_type', 'delivery')
        ->whereBetween('created_at', [$start, $end])
        ->where('order_active', 1)
        ->get()
        ->map(function($item){
            $item->order_number = $item->order_number ?? ($item->id - app("first_order_today"));
            return $item;
        });
        $take_away_order = $this->order
        ->select('id', 'date', 'user_id', 'branch_id', 'amount', 'service_fees',
        'order_status', 'order_type', 'payment_status', 'total_tax', 'total_discount',
        'created_at', 'updated_at', 'pos', 'delivery_id', 'address_id',
        'notes', 'coupon_discount', 'order_number', 'payment_method_id', 
        'status', 'points', 'rejected_reason', 'transaction_id', 'module_order_number', "delivery_fees")
        ->orderByDesc("created_at")
        ->where('cashier_man_id', $request->user()->id)
        ->where('order_type', 'take_away')
        ->whereBetween('created_at', [$start, $end])
        ->where('order_active', 1)
        ->get()
        ->map(function($item){
            $item->order_number = $item->order_number ?? ($item->id - app("first_order_today"));
            return $item;
        });
        $dine_in_order = $this->order
        ->select('id', 'date', 'user_id', 'branch_id', 'amount', 'service_fees',
        'order_status', 'order_type', 'payment_status', 'total_tax', 'total_discount',
        'created_at', 'updated_at', 'pos', 'delivery_id', 'address_id',
        'notes', 'coupon_discount', 'order_number', 'payment_method_id', 
        'status', 'points', 'rejected_reason', 'transaction_id', 'module_order_number', "delivery_fees")
        ->orderByDesc("created_at")
        ->where('cashier_man_id', $request->user()->id)
        ->where('order_type', 'dine_in')
        ->whereBetween('created_at', [$start, $end])
        ->where('order_active', 1)
        ->get()
        ->map(function($item){
            $item->order_number = $item->order_number ?? ($item->id - app("first_order_today"));
            return $item;
        });
        $car_slow_order = $this->order
        ->select('id', 'date', 'user_id', 'branch_id', 'amount', 'service_fees',
        'order_status', 'order_type', 'payment_status', 'total_tax', 'total_discount',
        'created_at', 'updated_at', 'pos', 'delivery_id', 'address_id',
        'notes', 'coupon_discount', 'order_number', 'payment_method_id', 
        'status', 'points', 'rejected_reason', 'transaction_id', 'module_order_number', "delivery_fees")
        ->orderByDesc("created_at")
        ->where('cashier_man_id', $request->user()->id)
        ->where('order_type', 'car_slow')
        ->whereBetween('created_at', [$start, $end])
        ->where('order_active', 1)
        ->get()
        ->map(function($item){
            $item->order_number = $item->order_number ?? ($item->id - app("first_order_today"));
            return $item;
        });
        $orders = [
            'delivery' => $delivery_order,
            'take_away' => $take_away_order,
            'dine_in' => $dine_in_order,
            'car_slow' => $car_slow_order,
        ];
        $orders_to_delivery = $this->order
        ->select('id', 'date', 'user_id', 'branch_id', 'amount', 'service_fees',
        'order_status', 'order_type', 'payment_status', 'total_tax', 'total_discount',
        'created_at', 'updated_at', 'pos', 'delivery_id', 'address_id',
        'notes', 'coupon_discount', 'order_number', 'payment_method_id', 
        'status', 'points', 'rejected_reason', 'transaction_id', 'module_order_number', 'delivery_fees')
        ->orderByDesc("created_at")
        ->where('cashier_man_id', $request->user()->id)
        ->where('order_type', 'delivery')
        ->whereNull('delivery_id')
        ->whereBetween('created_at', [$start, $end])
        ->where('order_active', 1)
        ->get()
        ->map(function($item){
            $item->order_number = $item->order_number ?? ($item->id - app("first_order_today"));
            return $item;
        });

        return response()->json([
            'all_orders' => $all_orders,
            'orders' => $orders,
            'orders_to_delivery' => $orders_to_delivery,
        ]);
    }

    public function printReceipt(Request $request)
    { 
        // cashier/printReceipt
        // $validator = Validator::make($request->all(), [
        //     'pdf' => 'required|file|mimes:pdf',
        // ]);
        // if ($validator->fails()) { // if Validate Make Error Return Message Error
        //     return response()->json([
        //         'errors' => $validator->errors(),
        //     ],400);
        // }
    
        // $connector = new WindowsPrintConnector("XPrinter");
        // $printer = new Printer($connector);
        // $pdf = $request->file('pdf');
        // $pdfPath = storage_path('app/public/temp_receipt.pdf');
        // $pdf->move(storage_path('app/public'), 'temp_receipt.pdf');
    
        // // Convert the PDF to image (use ImageMagick or imagick)
        // $imagick = new \Imagick();
        // $imagick->readImage($pdfPath);
        // $imagick->setImageFormat("png");
        // $imagePath = storage_path('app/public/temp_receipt.png');
        // $imagick->writeImage($imagePath);
    
        // // Print the image
        // $connector = new WindowsPrintConnector("XPrinter"); // Or CupsPrintConnector
        // $printer = new Printer($connector);
        // $printer->graphics(new \Mike42\Escpos\EscposImage($imagePath));
        // $printer->cut();
        // $printer->close();
    
        // return response()->json(['message' => 'Receipt printed successfully']);
                
        try {
            $connector = new WindowsPrintConnector("XP-370B"); 
            // $connector = new NetworkPrintConnector("192.168.1.15", 9100); 
            // Windows printer share name
            // OR use NetworkPrintConnector("192.168.0.100", 9100);

            $printer = new Printer($connector);
            $printer->pulse();  // This command sends a pulse to open the cash drawer
            // Print receipt content
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("My Store\n");
            $printer->text("123 Market Street\n");
            $printer->text("Tel: 0123456789\n");
            $printer->feed();

            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->text("Item        Qty    Price\n");
            $printer->text("--------------------------\n");
            $printer->text("Coffee       2     40.00\n");
            $printer->text("Donut        1     15.00\n");
            $printer->text("--------------------------\n");
            $printer->setJustification(Printer::JUSTIFY_RIGHT);
            $printer->text("TOTAL:       55.00\n");

            $printer->feed(2);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("Thank you!\n");
            $printer->cut();
            $printer->close();

            return response()->json(['message' => 'Printed successfully']);
        } catch (\Exception $e) {
            return response()->json(['errors' => 'Failed to print: ' . $e->getMessage()], 500);
        }
    }
    

    public function get_order(Request $request, $id){
        // /get_order/{id}
        $locale = $request->locale ?? "en";
        $order = $this->order
        ->select('id', 'order_details')
        ->where('id', $id)
        ->first();
        $data = $this->order_format($order->order_details, $locale);

        return response()->json([
            'order' => $data
        ]);
    }

    public function delivery_lists(Request $request){
        $delivery = $this->delivery
        ->where('status', 1)
        ->get()
        ?->select('id', 'f_name', 'l_name', 'phone', 'balance', 'image_link');
        $users = $this->user
        ->where('status', 1)
        ->get()
        ?->select('id', 'name', 'image_link', 'phone', 'phone_2');

        return response()->json([
            'deliveries' => $delivery,
            'users' => $users,
        ]);
    }

    public function delivery_order(DeliveryRequest $request){
        // /cashier/delivery_order
        // Keys
        // amount, total_tax, total_discount, notes, address_id
        // source, financials[{id, amount, description}], cash_with_delivery
        // cashier_id, user_id
        // products[{product_id, addons[{addon_id, count}], exclude_id[], extra_id[], 
        // variation[{variation_id, option_id[]}], count}]
        if($this->is_repeated_order($request)){
            return response()->json([
                "errors" => "order is repeated"
            ], 400);
        }
        $delivery_fees = Address::
        where("id", $request->address_id)
        ->first()?->zone?->price ?? 0; 
        if(!empty($request?->service_fees_id)){
            $service_fees = ServiceFees::
            where("id", $request?->service_fees_id)
            ->first(); 
        } 
        if(!$request->service_fees){
            if(empty($request?->service_fees_id)){
                $service_fees = ServiceFees::
                where("module", "pos")
                ->whereHas("branches", function($query){
                    $query->where("branches.id", auth()->user()->branch_id);
                })
                ->first();
            }
            else{ 
                $service_fees = ServiceFees::
                where("id", $request?->service_fees_id)
                ->first();
            }
            $service_amount = $service_fees?->amount ?? 0;
            if($request->type == "precentage"){
                $service_amount = $service_amount * $request->amount / 100;
            } 
            
            $request->merge([
                'service_fees' => $service_amount, 
            ]);
        }
        $activeShift = app(ShiftService::class)->resolveActiveShiftNumber($request->user());
        if (!$activeShift) {
            return response()->json([
                'errors' => 'You must open a shift first',
            ], 400);
        }
        $request->merge([
            'branch_id' => $request->user()->branch_id, 
            'order_type' => 'delivery',
            'cashier_man_id' =>$request->user()->id,
            'shift' => $activeShift,
            'pos' => 1,
            'cash_with_delivery' => $request->cash_with_delivery ?? false,
            "delivery_fees" => $delivery_fees,
        ]);
        if(!$request->user()->delivery){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        }
        if($request->dicount_id || $request->free_discount){
            if(!$request->user()->discount_perimission && $request->dicount_id){
                return response()->json([
                    'errors' => "You don't have perimission to make discount"
                ], 400);
            }
            if (!$request->password || 
            !password_verify($request->input('password'), $request->user()->password)) {
                return response()->json([
                    'errors' => 'Password is wrong'
                ], 400);
            }
        }
        if($request->module_id && $request->due_module > 0){ 
            $due_module = $this->module_financial($request->due_module, $request->module_id);
            if(!$due_module['success']){
                return response()->json([
                    'errors' => $due_module['errors']
                ], 400);
            }
        }
        if($request->due){
            if(!$request->user_id){
                return response()->json([
                    "errors" => "user_id is  required"
                ], 400); 
            }
            $user = $this->user
            ->where("id", $request->user_id)
            ->first();
            $due = $user->due + $request->due;
            if($user->max_due < $due){
                return response()->json([
                    "errors" => "user is exceed the alloed limit"
                ], 400); 
            }
        } 
        $kitchen_items = [];
        $order = $this->delivery_make_order($request);
        if (isset($order['errors']) && !empty($order['errors'])) {
            return response()->json($order, 400);
        }
        if(!$request->order_pending){
            $kitchen_items = $this->preparing_delivery($request, $order['order']->id);
            $kitchen_items = $kitchen_items['kitchen_items'];
        }
        if($request->due){
            $user_due = $this->user_due
            ->create([
                "user_id" => $request->user_id,
                "order_id" => $order["order"]->id,
                "cashier_id" => $request->user()->id,
                "amount" => $request->amount,
            ]); 
            $user = $this->user
            ->where("id", $request->user_id)
            ->first();
            $user->update([
                "due" => $user->due + $request->amount
            ]);
        }      
        // Pull Recipe
        $order_details = $order['order']->order_details;
        $products = $this->formatOrderDetailsForRecipePull($order_details, $request->bundles);
        $errors = $this->pull_recipe($products, $request->branch_id);
        if(!$errors['success']){
            return response()->json([
                "errors" => $errors['msg']
            ], 400);
        }
        event(new PrintOrder($order['order'])); 
        // _________________________________
 
        if($request->order_pending){
            return response()->json([
                'success' => "You draft order success", 
                'order_number' => $order['payment']->order_number ?? ($order['payment']->id - app("first_order_today")),
                'order_id' => $order['payment']['id'],
            ]); 
        }
        $locale = Setting::
        where("name", "setting_lang")
        ->first()?->setting ?? 'en';
        $financials = $this->get_financial($request, $locale);
        $address = $order['order']->address;
        $customer = $order['order']?->user;
        $delivery_fees = $order['order']->load('address.zone');
        $delivery_fees = $delivery_fees?->address?->zone?->price ?? 0;
        $reaturant_name = $this->company_info
        ->first()?->name;  

        return response()->json([
            "success" => $this->checkout_data($request),
            "service_fees_title" => $service_fees?->title ?? null,  
            'order_note' => $request->notes ?? null,
            'kitchen_items' => $kitchen_items,
            'kitchen_items_count' => count($kitchen_items), 
            'order_number' => $order['order']->getRawOriginal('order_number') ?? 'NULL_RAW',
            'order_id' => $order['order']->id,
            'debug_generated' => $order['order']->order_number,
            "financials" => $financials,
            "address" => $address,
            "delivery_fees" => $delivery_fees,
            "customer" => $customer,
            'caheir_name' => auth()->user()->user_name ?? null,
            "subtotal" => $request->amount,
            "reaturant_name" => $reaturant_name,
            "module_order_number" => $request->module_order_number ?? null,
            "total_tax" => $request->total_tax ?? 0,
            "total_discount" => $request->total_discount ?? 0,
            "service_fees" => $request->service_fees ?? null,
            "print_type" => $request->user()?->cashier?->print_type ?? null,
            "due_module" => $request->due_module ?? 0,
        ]);
    }

    public function determine_delivery(Request $request, $order_id){
        // /cashier/determine_delivery/{order_id}
        // Keys
        // delivery_id
        $validator = Validator::make($request->all(), [
            'delivery_id' => 'required|exists:deliveries,id',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }

        $order = $this->order
        ->where('id', $order_id)
        ->first();

        // if cash with delivery 
        if($order->cash_with_delivery){
            $delivery = $this->delivery
            ->where('id', $order->delivery_id)
            ->first();
            $delivery->balance += $order->amount;
        }
        $order->update([
            'delivery_id' => $request->delivery_id
        ]);

        return response()->json([
            'success' => 'You select delivery success'
        ]);
    }

    public function delivery_cash(Request $request){
        $validator = Validator::make($request->all(), [
            'delivery_id' => 'required|exists:deliveries,id',
            'amount' => 'required|numeric',
            'cashier_id' => 'required|exists:cashiers,id'
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        
        $delivery = $this->delivery
        ->where('id', $request->delivery_id)
        ->where('balance', '>=', $request->amount)
        ->first();
        if(empty($delivery)){
            return response()->json([
                'errors' => 'Delivery Balance less than ' . $request->amount
            ], 400);
        }
        $cashier_balance = $this->cashier_balance
        ->where('cashier_man_id', $request->user()->id)
        ->where('cashier_id', $request->cashier_id)
        ->where('shift_number', $request->user()->shift_number)
        ->first();
        if(!empty($cashier_balance)){
            $cashier_balance->balance += $request->amount;
            $cashier_balance->save();
        }
        else{
            $this->cashier_balance
            ->create([
                'balance' => $request->amount, 
                'cashier_id' => $request->cashier_id,
                'cashier_man_id' => $request->user()->id,
            ]);
        }
        $delivery->balance -= $request->amount;
        $delivery->save();

        return response()->json([
            'success' => 'You update data success'
        ]);
    }

    public function order_status(Request $request, $id){
        $validator = Validator::make($request->all(), [
            'delivery_status' => 'required|in:preparing,done,preparation,ready_for_delivery,out_for_delivery,delivered,returned',
        ]); 
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }

        $order = $this->order
        ->where('id', $id)
        ->where('pos', 1)
        ->first();
        if(empty($order)){
            return response()->json([
                'errors' => 'id is wrong'
            ], 400);
        } 
        if($order->delivery_status == 'returned'){
            $delivery = $this->delivery
            ->where('id', $order->delivery_id)
            ->first();
            if(!empty($delivery)){
                $delivery->balance -= $order->amount;
                $delivery->save();
            }
        } 
        if($order->delivery_status == "preparing"){
            $order->update([
                'order_status' => "confirmed",
                "delivery_status" => $request->delivery_status,
            ]);
        }
        else{
            $order->update([ 
                "delivery_status" => $request->delivery_status,
            ]);
        }

        return response()->json([
            'success' => 'You change status success'
        ]);
    }

    public function take_away_order(TakawayRequest $request){
        // /cashier/take_away_order
        // Keys
        // date, amount, total_tax, total_discount
        // notes, payment_method_id, order_type
        // products[{product_id, addons[{addon_id, count}], exclude_id[], extra_id[], 
        // variation[{variation_id, option_id[]}], count}]
        $financials = [];
        $locale = Setting::
        where("name", "setting_lang")
        ->first()?->setting ?? 'en';
        $reaturant_name = $this->company_info
        ->first()?->name; 
        $lock = null;
        if (!$request->repeated && !empty($request->client_order_token)) {
            $lock = Cache::lock('order_token_' . $request->client_order_token, 10);
            if (!$lock->get()) {
                return response()->json([
                    "errors" => "order is repeated"
                ], 400);
            }
        }

        try {
        if ($this->is_repeated_order($request)) {
            return response()->json([
                "errors" => "order is repeated"
            ], 400);
        }
        if(!empty($request?->service_fees_id)){
            $service_fees = ServiceFees::
            where("id", $request?->service_fees_id)
            ->first(); 
        } 
        if(!$request->service_fees){
            if(empty($request?->service_fees_id)){
                $service_fees = ServiceFees::
                where("module", "pos")
                ->whereHas("branches", function($query){
                    $query->where("branches.id", auth()->user()->branch_id);
                })
                ->first();
            }
            else{ 
                $service_fees = ServiceFees::
                where("id", $request?->service_fees_id)
                ->first();
            }
            $service_amount = $service_fees?->amount ?? 0;
            if($request->type == "precentage"){
                $service_amount = $service_amount * $request->amount / 100;
            } 
            
            $request->merge([
                'service_fees' => $service_amount, 
            ]);
        }
        $activeShift = app(ShiftService::class)->resolveActiveShiftNumber($request->user());
        if (!$activeShift) {
            return response()->json([
                'errors' => 'You must open a shift first',
            ], 400);
        }
        $request->merge([  
            'branch_id' => $request->user()->branch_id,
            'order_type' => 'take_away',
            'cashier_man_id' =>$request->user()->id,
            'shift' => $activeShift,
            'pos' => 1,
            'status' => 1,
            'take_away_status' => 'preparing',
        ]);
        if(!$request->user()->take_away){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        }
        $errors = $this->finantion_validation($request);
        if(isset($errors['errors'])){
            return response()->json([
                'errors' => $errors,
            ], 400);
        }
        if($request->due && !$request->user_id){ 
            return response()->json([
                "errors" => "user_id is required"
            ], 400); 
        }
        if($request->dicount_id || $request->free_discount){
            if(!$request->user()->discount_perimission && $request->dicount_id){
                return response()->json([
                    'errors' => "You don't have perimission to make discount"
                ], 400);
            }
            if (!$request->password || 
            !password_verify($request->input('password'), $request->user()->password)) {
                return response()->json([
                    'errors' => 'Password is wrong'
                ], 400);
            }
        }
        if($request->module_id && $request->due_module > 0){ 
            $due_module = $this->module_financial($request->due_module, $request->module_id);
            if(!$due_module['success']){
                return response()->json([
                    'errors' => $due_module['errors']
                ], 400);
            }
        }
        if($request->due){
            $user = $this->user
            ->where("id", $request->user_id)
            ->first();
            $due = $user->due + $request->amount;
            if($user->max_due < $due){
                return response()->json([
                    "errors" => "user is exceed the alloed limit"
                ], 400); 
            }
        } 
        $kitchen_items = [];
        DB::beginTransaction();
        try {
            if($request->order_pending){
                $order = $this->take_away_make_order($request);
                if(isset($order["errors"])){
                    DB::rollBack();
                    return response()->json([
                        "errors" => $order["errors"]
                    ]);
                }
                if($request->prepare_order){
                    $kitchen_items = $this->preparing_takeaway($request, $order['order']->id);
                    $order['order']->take_away_status = "preparing";
                    $kitchen_items = $kitchen_items['kitchen_items'];
                }
            }
            else{
                $order = $this->take_away_make_order($request);
                if(isset($order["errors"])){
                    DB::rollBack();
                    return response()->json([
                        "errors" => $order["errors"]
                    ]);
                }
                if($request->prepare_order){
                    $kitchen_items = $this->preparing_takeaway($request, $order['order']->id);
                    $order['order']->take_away_status = "pick_up";
                    $kitchen_items = $kitchen_items['kitchen_items'];
                }
                if($request->due){
                    $user_due = $this->user_due
                    ->create([
                        "user_id" => $request->user_id,
                        "order_id" => $order["order"]->id,
                        "cashier_id" => $request->user()->id,
                        "amount" => $request->amount,
                    ]); 
                    $user = $this->user
                    ->where("id", $request->user_id)
                    ->first();
                    $user->update([
                        "due" => $user->due + $request->amount
                    ]);
                }
            }
            // Pull Recipe
            $order_details = $order["order"]->order_details;
            $products = $this->formatOrderDetailsForRecipePull($order_details, $request->bundles);
            $errors = $this->pull_recipe($products, $request->user()->branch_id); 
            if(!$errors['success']){
                DB::rollBack();
                return response()->json([
                    "errors" => $errors['msg']
                ], 400);
            } 
            $order['order']['order_number'] = $this->order_num_today($order['order']->id); 
            $order['order']->save();
            DB::commit();
        } catch (QueryException $e) {
            DB::rollBack();
            if ($e->getCode() === '23000' || ($e->errorInfo[1] ?? null) === 1062) {
                return response()->json([
                    "errors" => "order is repeated"
                ], 400);
            }
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $type = "تيك اواى";
        $caheir_name = $request->user()->user_name;
        $address = Branch::where("id", $request->user()->branch_id)
        ->first()?->address;
        //_________________________________
         
        // _________________________________

        $customer = $order['order']?->user;
        if($request->order_pending){
            return response()->json([
                "success" => $this->checkout_data($request),
                "service_fees_title" => $service_fees?->title ?? null, 
                'order_note' => $request->notes ?? null,
                "kitchen_items" => $kitchen_items,  
                'order_number' => $this->order_num_today($order['order']->id), 
                'new' => app("first_order_today"), 
                'type' => $type,
                'customer' => $customer,
                'caheir_name' => $caheir_name,
                "subtotal" => $request->amount,
                'address' => $address,
                'financials' => $financials,
                'reaturant_name' => $reaturant_name,
                'date' => now(),
                "module_order_number" => $request->module_order_number ?? null,
                "service_fees" => $request->service_fees ?? null,
                "total_tax" => $request->total_tax ?? 0,
                "total_discount" => $request->total_discount ?? 0,
                "print_type" => $request->user()?->cashier?->print_type ?? null,
                'order_id' => $order['order']['id'],
                "due_module" => $request->due_module ?? 0,
            ]);
        }
        $financials = $this->get_financial($request, $locale);  

        $customer = $order['order']->user;
        $order['order']->save();
        return response()->json([ 
            "success" => $this->checkout_data($request),
            "service_fees_title" => $service_fees?->title ?? null, 
            'order_note' => $request->notes ?? null,
            "kitchen_items" => $kitchen_items,  
            'order_number' => $this->order_num_today($order['order']->id), 
            'new' => app("first_order_today"), 
            'type' => $type,
            'caheir_name' => $caheir_name,
            "customer" => $customer,
            "subtotal" => $request->amount,
            'address' => $address,
            'financials' => $financials,
            'reaturant_name' => $reaturant_name,
            'date' => now(),
            "module_order_number" => $request->module_order_number ?? null,
            "service_fees" => $request->service_fees ?? null,
            "total_tax" => $request->total_tax ?? 0,
            "total_discount" => $request->total_discount ?? 0,
            "print_type" => $request->user()?->cashier?->print_type ?? null,
            "due_module" => $request->due_module ?? 0,
        ]);
        } finally {
            $lock?->release();
        }
    }

    public function dine_in_order(DineinItemRequest $request){
        // /cashier/dine_in_order
        // Keys
        // amount, total_tax, total_discount, table_id
        // notes
        // products[{product_id, addons[{addon_id, count}], exclude_id[], extra_id[], 
        // variation[{variation_id, option_id[]}], count}]
  
        $validator = Validator::make($request->all(), [
            'table_id' => 'required|exists:cafe_tables,id',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        if(!$request->user()->dine_in){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        }
        $activeShift = app(ShiftService::class)->resolveActiveShiftNumber($request->user());
        if (!$activeShift) {
            return response()->json([
                'errors' => 'You must open a shift first',
            ], 400);
        }
        $request->merge([
            'branch_id' => $request->user()->branch_id,
            'user_id' => 'empty',
            'order_type' => 'dine_in',
            'cashier_man_id' =>$request->user()->id,
            'shift' => $activeShift,
        ]);
        DB::beginTransaction();
        try {
            $order = $this->make_order_cart($request);
            if (isset($order['errors']) && !empty($order['errors'])) {
                DB::rollBack();
                return response()->json($order, 400);
            }
            $this->cafe_table
            ->where('id', $request->table_id)
            ->update([
                'current_status' => 'not_available_with_order'
            ]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $order_data = $this->order_format($order['payment'], 0);

  
        return response()->json([ 
            "cart_id" => $order['payment']->id
        ]);
    } 

    public function end_time_session(Request $request) {
        $validator = Validator::make($request->all(), [
            'cart_id' => 'required|exists:order_carts,id',
            'time_end' => 'required',
            'amount' => 'required|numeric',
            'prepration_status' => 'required|string'
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 400);
        }
        $order_cart = OrderCart::where('id', $request->cart_id)->first();
        if ($order_cart) {
            $order_cart->update([
                'time_end' => $request->time_end,
                'amount' => $request->amount,
                'prepration_status' => $request->prepration_status,
            ]);
            // Also update the JSON cart data to reflect the prepration_status
            $cart_data = json_decode(json_encode($order_cart->cart), true);
            if (is_array($cart_data)) {
                foreach ($cart_data as &$item) {
                    if (isset($item['product']) && is_array($item['product'])) {
                        foreach ($item['product'] as &$prod) {
                            $prod['prepration'] = $request->prepration_status;
                        }
                    }
                }
                $order_cart->cart = json_encode($cart_data);
                $order_cart->save();
            }
        }
        return response()->json(['success' => true]);
    }

    public function update_dine_in_order(DineinItemRequest $request){
        // /cashier/dine_in_order
        // Keys
        // amount, total_tax, total_discount, table_id
        // notes
        // products[{product_id, addons[{addon_id, count}], exclude_id[], extra_id[], 
        // variation[{variation_id, option_id[]}], count}]
  
        $validator = Validator::make($request->all(), [
            'cart_id' => 'required|exists:order_carts,id',
            'table_id' => 'required|exists:cafe_tables,id',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        if(!$request->user()->dine_in){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        }
        $activeShift = app(ShiftService::class)->resolveActiveShiftNumber($request->user());
        if (!$activeShift) {
            return response()->json([
                'errors' => 'You must open a shift first',
            ], 400);
        }
        $request->merge([
            'branch_id' => $request->user()->branch_id,
            'user_id' => 'empty',
            'order_type' => 'dine_in',
            'cashier_man_id' =>$request->user()->id,
            'shift' => $activeShift,
        ]);
        DB::beginTransaction();
        try {
            $order_cart = OrderCart::where("id", $request->cart_id)
            ->where("prepration_status", "watting")
            ->lockForUpdate()
            ->first();
            if(!$order_cart){
                DB::rollBack();
                return response()->json([
                    "errors" => "status must be waiting"
                ], 400);
            }
            $order_cart->delete();
            $order = $this->make_order_cart($request);
            if (isset($order['errors']) && !empty($order['errors'])) {
                DB::rollBack();
                return response()->json($order, 400);
            }
            $this->cafe_table
            ->where('id', $request->table_id)
            ->update([
                'current_status' => 'not_available_with_order'
            ]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $order_data = $this->order_format($order['payment'], 0);

  
        return response()->json([ 
            "cart_id" => $order['payment']->id
        ]);
    }

    public function dine_in_table_carts(Request $request, $id){
        // /cashier/dine_in_table_carts/{id}
        if(!$request->user()->dine_in){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        }
        $tables_ids = $this->cafe_table
        ->where('id', $id)
        ->orWhere('main_table_id', $id)
        ->pluck('id')
        ->toArray();
        $order_cart = $this->order_cart
        ->whereIn('table_id', $tables_ids)
        ->get();
        $carts = [];
        foreach ($order_cart as $key => $item) {
            $order_item = $this->order_format($item, $key);
            $carts[] = $order_item;
        }

        return response()->json([
            'carts' => $carts
        ]);
    }

    public function dine_in_table_order(Request $request, $id){
        // /cashier/dine_in_table_order/{id}
        $tables_ids = $this->cafe_table
        ->where('id', $id)
        ->orWhere('main_table_id', $id)
        ->pluck('id')
        ->toArray();
        $order_cart = $this->order_cart
        ->whereIn('table_id', $tables_ids)
        ->with(["bundles" => function($query){
            $query->with(["bundle" => function($query2){
                $query2->with("discount", "tax", 
                //"translations"
            );
            }, "variations" => function($query2){
                $query2->with(["variation", "options" => function($query3){
                    $query3->with("option");
                }]);
            }]);
        }])
        ->get()
        ->map(function($item){
            $item->bundles_items = $item->bundles
            ?->map(function($bundle_item){
                return [
                    'name' => $bundle_item?->bundle?->name,
                    'image' => $bundle_item?->bundle?->image_link,
                    'price' => $bundle_item?->bundle?->price,
                    'discount' => $bundle_item?->bundle?->discount,
                    'tax' => $bundle_item?->bundle?->tax,
                    'variations' => $bundle_item?->variations
                    ?->map(function($element){
                        return [
                            "name" => $element?->variation?->name,
                            "options" => $element?->options
                            ?->map(function($element2){
                                return [
                                    "name" => $element2?->option?->name
                                ];
                            }),
                        ];
                    })
                ];
            });
            return $item;
        });
        $orders = collect([]);
        foreach ($order_cart as $key => $item) {
            $order_items = $this->order_format($item, $key); 
            foreach ($order_items as $order_item) {
                $newItem = collect($order_item);
                $isProductTime = data_get($newItem, 'product_time');
                $index = $isProductTime ? false : $orders->search(function ($item) use ($newItem) {
                    return data_get($item, 'variation_selected') == data_get($newItem, 'variation_selected')
                        && data_get($item, 'id') == data_get($newItem, 'id')
                        && data_get($item, 'extras') == data_get($newItem, 'extras')
                        && data_get($item, 'excludes') == data_get($newItem, 'excludes')
                        && data_get($item, 'prepration') == data_get($newItem, 'prepration');
                });
                
                if ($index !== false) { 
                    $added   = data_get($newItem, 'count');
                    $orders[$index]['count'] += $added;
                } else {
                    $orders = $orders->push($newItem);
                }
            }
        }
        $bundles = $orders
        ->pluck('bundles')
        ->filter(fn ($bundle) => count($bundle) > 0)
        ->values()
        ->flatten(1);
        $orders = $orders->map(fn ($item) => collect($item)->except('bundles'));

        return response()->json([
            'success' => $orders,
            'bundles' => $bundles,
        ]);
    }

    public function preparing(Request $request){
        $validator = Validator::make($request->all(), [
            'preparing' => 'required',
            'preparing.*.cart_id' => 'required|exists:order_carts,id',
            'preparing.*.status' => 'required|in:preparing,preparation,done,pick_up',
            'preparing.*.count' => 'required|numeric',
            'table_id' => 'required|exists:cafe_tables,id',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        
        $kitchen_order = [];
        $kitchen_items = [];
        $table_number = CafeTable::
        where("id", $request->table_id)
        ->first()?->table_number ?? null;
        foreach ($request->preparing as $value) {
            $order_cart = $this->order_cart
            ->where('id', $value['cart_id'])
            ->first();
            if(empty($order_cart)){
                continue;
            }
            $preparing = $order_cart->cart;
            $order_cart->prepration_status = $value['status'];  
            $order_cart->save();
            $order_item = $this->dine_in_print($order_cart);
            $order_item = collect($order_item);

            $element = $order_item[0];
            $kitchen = $this->kitchen
            ->where(function($q) use($element){
                $q->whereHas('products', function($query) use ($element){
                    $query->where('products.id', $element['id']);
                })
                ->orWhereHas('category', function($query) use ($element){
                    $query->where('categories.id', $element['category_id'])
                    ->orWhere('categories.id', $element['sub_category_id']);
                });
            })
            ->where('branch_id', $request->user()->branch_id)
            ->with(["printer" => function($query){
                $query->orWhereJsonContains("module", "dine_in");
            }])
            ->first(); 
            $printers = $kitchen?->printer ?? collect([]);
            if($printers->count() > 0){ 
                $kitchen->print_name = $printers[0]->print_name;
                $kitchen->print_ip = $printers[0]->print_ip;
                $kitchen->print_status = $printers[0]->print_status;
                $kitchen->print_type = $printers[0]->print_type;
                $kitchen->print_port = $printers[0]->print_port;
            }
            if(!empty($kitchen)){
                $kitchens = Kitchen::
                where(function($q) use($element){
                    $q->whereHas('products', function($query) use ($element){
                        $query->where('products.id', $element['id']);
                    })
                    ->orWhereHas('category', function($query) use ($element){
                        $query->where('categories.id', $element['category_id'])
                        ->orWhere('categories.id', $element['sub_category_id']);
                    });
                })
                ->where('branch_id', $request->user()->branch_id)
                ->with(["printer" => function($query){
                    $query->orWhereJsonContains("module", "dine_in");
                }])
                ->get()
                ->map(function($item){ 
                    $printers = $item->printer;
                    if($printers->count() > 0){ 
                        $item->print_name = $printers[0]->print_name;
                        $item->print_ip = $printers[0]->print_ip;
                        $item->print_status = $printers[0]->print_status;
                        $item->print_type = $printers[0]->print_type;
                        $item->print_port = $printers[0]->print_port;
                    }

                    return $item;
                }); 
                $element['cart_id'] = $value['cart_id']; 
                $element['count'] = $value['count']; 
                foreach ($kitchens as $kitchen) {
                    $kitchen_items[$kitchen->id] = $kitchen;
                    $kitchen_order[$kitchen->id][] = $element;
                }
            }
        }
        $orders = []; 
        foreach ($kitchen_order as $key => $item) {
            foreach ($item as $order_element) {
                $this->kitchen_order
                ->create([
                    'table_id' => $request->table_id,
                    'kitchen_id' => $key,
                    'order' => json_encode([$order_element]),
                    'type' => 'dine_in',
                    'cart_id' => $order_element['cart_id'],
                ]);
            }

            $orders[] = $item[0];

            // نضيف order للـ model بطريقة صحيحة
            $kitchen_items[$key]->order = $item;
        }

        $kitchen_items = array_values($kitchen_items); 

        foreach ($kitchen_items as $k => $kitchen) {

            $value_items = $kitchen->order;

            foreach ($value_items as $val_key => $value_item) {

                $items = collect($value_item);

                $peice_items = $items->where("weight", 0)->count() > 0
                ? $items->where("weight", 0)['count']
                : 0;

                $weight_items = $items->where("weight", 1)->count() > 0 ? 1 : 0;

                $value_items[$val_key]['order_count'] = $peice_items + $weight_items;
            }

            $kitchen->order = $value_items;
        }

        
        return response()->json([
            'success' => 'You perpare success',
            "kitchen_items" => $kitchen_items,
            "table_number" => $table_number
        ]);
    }

    public function dine_in_payment(DineinOrderRequest $request){
        // /cashier/dine_in_payment
        // Keys
        // date, amount, total_tax, total_discount
        // notes, payment_method_id, table_id 
        if(!$request->user()->dine_in){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        }
        $lock = null;
        if (!$request->repeated && !empty($request->client_order_token)) {
            $lock = Cache::lock('order_token_' . $request->client_order_token, 10);
            if (!$lock->get()) {
                return response()->json([
                    "errors" => "order is repeated"
                ], 400);
            }
        }
        try {
        if ($this->is_repeated_order($request)) {
            return response()->json([
                "errors" => "order is repeated"
            ], 400);
        }
        if(!empty($request?->service_fees_id)){
            $service_fees = ServiceFees::
            where("id", $request?->service_fees_id)
            ->first(); 
        } 
        if(!$request->service_fees){
            if(empty($request?->service_fees_id)){
                $service_fees = ServiceFees::
                where("module", "pos")
                ->whereHas("branches", function($query){
                    $query->where("branches.id", auth()->user()->branch_id);
                })
                ->first();
            }
            else{ 
                $service_fees = ServiceFees::
                where("id", $request?->service_fees_id)
                ->first();
            }
            $service_amount = $service_fees?->amount ?? 0;
            if($request->type == "precentage"){
                $service_amount = $service_amount * $request->amount / 100;
            } 
            
            $request->merge([
                'service_fees' => $service_amount, 
            ]);
        }
        $activeShift = app(ShiftService::class)->resolveActiveShiftNumber($request->user());
        if (!$activeShift) {
            return response()->json([
                'errors' => 'You must open a shift first',
            ], 400);
        }
        $request->merge([  
            'branch_id' => $request->user()->branch_id,
            'order_type' => 'dine_in',
            'cashier_man_id' =>$request->user()->id,
            'shift' => $activeShift,
            'pos' => 1,
            'status' => 1,
        ]); 
        if($request->due && !$request->user_id){ 
            return response()->json([
                "errors" => "user_id is required"
            ], 400); 
        }
        if($request->module_id && $request->due_module > 0){ 
            $due_module = $this->module_financial($request->due_module, $request->module_id);
            if(!$due_module['success']){
                return response()->json([
                    'errors' => $due_module['errors']
                ], 400);
            }
        }
        if($request->due){
            $user = $this->user
            ->where("id", $request->user_id)
            ->first();
            $due = $user->due + $request->amount;
            if($user->max_due < $due){
                return response()->json([
                    "errors" => "user is exceed the alloed limit"
                ], 400); 
            }
        }
        $errors = $this->finantion_validation($request);
        if(isset($errors['errors'])){
            return response()->json([
                'errors' => $errors,
            ], 400);
        }
        if($request->dicount_id || $request->free_discount){
            if(!$request->user()->discount_perimission && $request->dicount_id){
                return response()->json([
                    'errors' => "You don't have perimission to make discount"
                ], 400);
            }
            if (!$request->password || 
            !password_verify($request->input('password'), $request->user()->password)) {
                return response()->json([
                    'errors' => 'Password is wrong'
                ], 400);
            }
        }
        $tables_ids = $this->cafe_table
        ->where('id', $request->table_id)
        ->orWhere('main_table_id', $request->table_id)
        ->pluck('id')
        ->toArray();
        $order_carts = $this->order_cart
        ->whereIn('table_id', $tables_ids)
        ->get(); 
        $tables_item = $this->cafe_table
        ->where('id', $request->table_id)
        ->orWhere('main_table_id', $request->table_id)
        ->first();
        $request->merge([  
            'captain_id' => $tables_item->captain_id,  
        ]);  
        $orders = collect([]);
        $product = [];
        foreach ($order_carts as $key => $item) {
            $order_item = $this->order_format($item, $key);
            $orders = $orders->merge($order_item);
        }
       
        foreach ($orders as $key => $item) {
            $product[$key]['exclude_id'] = collect($item->excludes)->pluck('id');
            $product[$key]['extra_id'] = collect($item->extras)->pluck('id');
            $product[$key]['variation'] = collect($item->variation_selected)->map(function($element){
                return [
                    'variation_id' => $element->id,
                    'option_id' => collect($element->options)->pluck('id'),
                ];
            });
            $product[$key]['addons'] = collect($item->addons_selected)->map(function($element){
                return [
                    'addon_id' => ($element->id),
                    'count' => ($element->count),
                ];
            }); 
        
            $product[$key]['count'] = $item->count;
            $product[$key]['product_id'] = $item->id;
        } 
        
        DB::beginTransaction();
        try {
            $order = $this->dine_in_make_order($request);
            if (isset($order['errors']) && !empty($order['errors'])) {
                DB::rollBack();
                return response()->json($order, 400);
            } 
            $order['payment']['cart'] = $order['payment']['order_details'];
            $order_items = $this->order_format(($order['payment']), 0);
            // Pull Recipe
            $order_details = $order['payment']['order_details'];
            $products = $this->formatOrderDetailsForRecipePull($order_details, $request->bundles);
            $errors = $this->pull_recipe($products, $request->user()->branch_id); 
            if(!$errors['success']){
                DB::rollBack();
                return response()->json([
                    "errors" => $errors['msg']
                ], 400);
            }
            if($request->due){
                $this->user->where("id", $request->user_id)->increment('due', $request->amount);
            }
            // _________________________________
            $this->cafe_table
            ->whereIn('id', $tables_ids)
            ->update([
                'current_status' => 'not_available_but_checkout'
            ]);
            $f_cashier_name = $this->order_cart
            ->whereIn('table_id', $tables_ids)
            ->orderBy("created_at")
            ->first()?->cashier_man?->user_name;
            $order_cart = $this->order_cart
            ->whereIn('table_id', $tables_ids)
            ->delete();
            $this->checkout_request_query
            ->where("table_id", $request->table_id)
            ->delete();
            if(!$request->order_pending){
                TablePeople::
                where("table_id", $request->table_id)
                ->where("is_active", 1) 
                ->update([
                    "is_active" => false,
                    "shift_number" => $request->user()->shift_number
                ]);
            }
            DB::commit();
        } catch (QueryException $e) {
            DB::rollBack();
            if ($e->getCode() === '23000' || ($e->errorInfo[1] ?? null) === 1062) {
                return response()->json([
                    "errors" => "order is repeated"
                ], 400);
            }
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
 
        if($request->order_pending){
            return response()->json([
                'success' => "You draft order success",  
                'order_number' => $this->order_num_today($order['payment']['id']), 
                'order_id' => $order['payment']['id'],
            ]); 
        }
        $locale = Setting::
        where("name", "setting_lang")
        ->first()?->setting ?? 'en';
        $financials = $this->get_financial($request, $locale); 
 
        $table_item = $this->cafe_table
        ->where('id', $request->table_id) 
        ->first();
        $preparation_num = $table_item?->preparation_num ?? null;
        $reaturant_name = $this->company_info
        ->first()?->name; 

        $customer = $order['payment']?->user;
        
        return response()->json([
            'success' => $this->checkout_data($request), 
            "service_fees_title" => $service_fees?->title ?? null,  
            'order_note' => $request->notes ?? null, 
            'order_number' => $this->order_num_today($order['payment']['id']), 
            'order_id' => $this->order_num_today($order['payment']['id']), 
            "customer" => $customer,
            "financials" => $financials,
            "subtotal" => $request->amount,
            "reaturant_name" => $reaturant_name,
            "f_cashier_name" => $f_cashier_name ?? auth()->user()->user_name,
            'caheir_name' => auth()->user()->user_name ?? null,

            "service_fees" => $request->service_fees ?? null,
            "module_order_number" => $request->module_order_number ?? null,
            "preparation_num" => $preparation_num,
            "table_number" => $table_item?->table_number,
            "total_tax" => $request->total_tax ?? 0,
            "total_discount" => $request->total_discount ?? 0,
            "print_type" => $request->user()?->cashier?->print_type ?? null,
            "due_module" => $request->due_module ?? 0,
        ]);
        } finally {
            $lock?->release();
        }
    }

    public function dine_in_split_payment(DineinSplitRequest $request){
        // /cashier/delivery_order
        // Keys
        // amount, total_tax, total_discount, notes, address_id
        // source, financials[{id, amount, description}], cash_with_delivery
        // cashier_id, user_id
        // products[{product_id, addons[{addon_id, count}], exclude_id[], extra_id[], 
        // variation[{variation_id, option_id[]}], count}]
        
        if(!empty($request?->service_fees_id)){
            $service_fees = ServiceFees::
            where("id", $request?->service_fees_id)
            ->first(); 
        }
        if(!$request->service_fees){
            if(empty($request?->service_fees_id)){
                $service_fees = ServiceFees::
                where("module", "pos")
                ->whereHas("branches", function($query){
                    $query->where("branches.id", auth()->user()->branch_id);
                })
                ->first();
            }
            else{ 
                $service_fees = ServiceFees::
                where("id", $request?->service_fees_id)
                ->first();
            }
            $service_amount = $service_fees?->amount ?? 0;
            if($request->type == "precentage"){
                $service_amount = $service_amount * $request->amount / 100;
            } 
            
            $request->merge([
                'service_fees' => $service_amount, 
            ]);
        }
        if(!$request->user()->dine_in){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        }
        $lock = null;
        if (!$request->repeated && !empty($request->client_order_token)) {
            $lock = Cache::lock('order_token_' . $request->client_order_token, 10);
            if (!$lock->get()) {
                return response()->json([
                    "errors" => "order is repeated"
                ], 400);
            }
        }
        try {
        if ($this->is_repeated_order($request)) {
            return response()->json([
                "errors" => "order is repeated"
            ], 400);
        }
        $activeShift = app(ShiftService::class)->resolveActiveShiftNumber($request->user());
        if (!$activeShift) {
            return response()->json([
                'errors' => 'You must open a shift first',
            ], 400);
        }
        $request->merge([
            'branch_id' => $request->user()->branch_id, 
            'order_type' => 'dine_in',
            'cashier_man_id' =>$request->user()->id,
            'shift' => $activeShift,
            'pos' => 1, 
        ]);
        $errors = $this->finantion_validation($request);
        if(isset($errors['errors'])){
            return response()->json([
                'errors' => $errors,
            ], 400);
        }
        if($request->module_id && $request->due_module > 0){ 
            $due_module = $this->module_financial($request->due_module, $request->module_id);
            if(!$due_module['success']){
                return response()->json([
                    'errors' => $due_module['errors']
                ], 400);
            }
        }
        if($request->due && !$request->user_id){ 
            return response()->json([
                "errors" => "user_id is required"
            ], 400); 
        }
        if($request->due){
            $user = $this->user
            ->where("id", $request->user_id)
            ->first();
            $due = $user->due + $request->amount;
            if($user->max_due < $due){
                return response()->json([
                    "errors" => "user is exceed the alloed limit"
                ], 400); 
            }
        }
        if($request->dicount_id || $request->free_discount){
            if(!$request->user()->discount_perimission && $request->dicount_id){
                return response()->json([
                    'errors' => "You don't have perimission to make discount"
                ], 400);
            }
            if (!$request->password || 
            !password_verify($request->input('password'), $request->user()->password)) {
                return response()->json([
                    'errors' => 'Password is wrong'
                ], 400);
            }
        } 
        $order_carts = $this->order_cart
        ->whereIn('id', $request->cart_id)
        ->get();
        
        $tables_item = $this->cafe_table
        ->where('id', $request->table_id)
        ->orWhere('main_table_id', $request->table_id)
        ->first();
        $request->merge([  
            'captain_id' => $tables_item->captain_id,  
        ]);  
        DB::beginTransaction();
        try {
            $order = $this->dine_in_make_order($request);
            if (isset($order['errors']) && !empty($order['errors'])) {
                DB::rollBack();
                return response()->json($order, 400);
            } 
            $order_number = $this->order_num_today($order['payment']['id']);
            $order_id = $order_number;
            $order['payment']['cart'] = $order['payment']['order_details'];
            // $order = $this->order_format(($order['payment']), 0);
            // Pull Recipe
            $order_details = $order['payment']['order_details'];
            $products = $this->formatOrderDetailsForRecipePull($order_details, $request->bundles);
            $errors = $this->pull_recipe($products, $request->user()->branch_id); 
            if(!$errors['success']){
                DB::rollBack();
                return response()->json([
                    "errors" => $errors['msg']
                ], 400);
            }
            if($request->due){
                $this->user->where("id", $request->user_id)->increment('due', $request->amount);
            }
            // _________________________________
            $order_cart = $this->order_cart
            ->whereIn('id', $request->cart_id)
            ->delete();
            $this->checkout_request_query
            ->where("table_id", $request->table_id)
            ->delete();
            DB::commit();
        } catch (QueryException $e) {
            DB::rollBack();
            if ($e->getCode() === '23000' || ($e->errorInfo[1] ?? null) === 1062) {
                return response()->json([
                    "errors" => "order is repeated"
                ], 400);
            }
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

 
        if($request->order_pending){
            return response()->json([
                'success' => "You draft order success",  
                'order_number' => $this->order_num_today($order['payment']['id']), 
                'order_id' => $order_id,
            ]); 
        }
        $locale = Setting::
        where("name", "setting_lang")
        ->first()?->setting ?? 'en';
        $financials = $this->get_financial($request, $locale);
 
        $table_item = $this->cafe_table
        ->where('id', $request->table_id) 
        ->first();
        $preparation_num = $table_item?->preparation_num ?? null; 
        $reaturant_name = $this->company_info
        ->first()?->name; 
        $customer = $order['payment']?->user;

        return response()->json([
            "success" => $this->checkout_data($request),
            "service_fees_title" => $service_fees?->title ?? null,
            'order_note' => $request->notes ?? null,
            'order_number' => $order_number,
            'order_id' => $order_id, 
            'customer' => $customer, 
            'caheir_name' => auth()->user()->user_name ?? null,
            'order_id' => $this->order_num_today($order['payment']['id']), 
            "subtotal" => $request->amount,
            'financials' => $financials,
            "service_fees" => $request->service_fees ?? null,
            "module_order_number" => $request->module_order_number ?? null,
            "preparation_num" => $preparation_num,
            "table_number" => $table_item?->table_number,
            "reaturant_name" => $reaturant_name,
            "print_type" => $request->user()?->cashier?->print_type ?? null,
            "due_module" => $request->due_module ?? 0,
        ]);
        } finally {
            $lock?->release();
        }
    } 

    public function tables_status(Request $request, $id){
        // /cashier/tables_status/{id}
        // Keys
        // current_status => [available,not_available_pre_order,not_available_with_order,not_available_but_checkout,reserved]
        $validator = Validator::make($request->all(), [
            'current_status' => 'required|in:available,not_available_pre_order,not_available_with_order,not_available_but_checkout,reserved',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        $tables_ids = $this->cafe_table
        ->where('id', $id)
        ->orWhere('main_table_id', $id)
        ->pluck('id')
        ->toArray();
        $table_item = $this->cafe_table
        ->where('id', $id) 
        ->first();
        //,,not_available_with_order, 
        // reserved, not_available_pre_order, not_available_but_checkout
        
        if($table_item->current_status == "reserved" && $request?->current_status != "not_available_pre_order" 
        && $request?->current_status != "available" ){
            return response()->json([
                'errors' => "Status must be pre order or available"
            ], 400);
        }
        if($table_item->current_status == "not_available_pre_order" && $request?->current_status != "available" ){
            return response()->json([
                'errors' => "Status must available"
            ], 400);
        }
        if($table_item->current_status == "not_available_but_checkout" && $request?->current_status != "available" ){
            return response()->json([
                'errors' => "Status must available"
            ], 400);
        }
        if($table_item->current_status == "available" && $request?->current_status != "reserved" &&
        $request?->current_status != "not_available_pre_order"){
            return response()->json([
                'errors' => "Status must reserved or not_available_pre_order"
            ], 400);
        }
        if($request?->current_status == "not_available_with_order"){
            return response()->json([
                'errors' => "status updated after checkout"
            ], 400);
        }
        // _______________________________________________________________
        if($request->current_status == "not_available_pre_order" || $request?->current_status == "available"){
            $this->cafe_table
            ->whereIn('id', $tables_ids)
            ->update([
                'start_timer' => now(),
                'current_status' => $request->current_status
            ]);
        }
        else{
            $this->cafe_table
            ->whereIn('id', $tables_ids)
            ->update([
                'current_status' => $request->current_status
            ]);
        }

        return response()->json([
            'success' => $request->current_status
        ]);
    }

    public function take_away_status(Request $request, $id){
        $validator = Validator::make($request->all(), [
            'take_away_status' => 'required|in:preparing,done,preparation,pick_up',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        $status_arr = ['watting', 'preparing', 'preparation', 'done', 'pick_up'];
        $order = $this->order
        ->where('id', $id)
        ->first();
        $kitchen_items = [];
        $old_status = array_search($order->take_away_status, $status_arr);
        $new_status = array_search($request->take_away_status, $status_arr);
        if($new_status <= $old_status){
            return response()->json([
                'errors' => 'You can not back by status'
            ], 400);
        }
        if($request->take_away_status == 'preparing'){
            $order_details = $order->order_details;
            $products = $this->formatOrderDetailsForRecipePull($order_details, $request->bundles);
            $errors = $this->pull_recipe($products, $request->user()->branch_id); 
            if(!$errors['success']){
                return response()->json([
                    "errors" => $errors['msg']
                ], 400);
            }    
            $kitchen_items = $this->preparing_takeaway($request, $id);
            $kitchen_items = $kitchen_items['kitchen_items'];
  
            $order->order_status = "confirmed";
        }
        $order->take_away_status = $request->take_away_status;
        $order->save();

        return response()->json([
            'success' => 'You update status success',
            'kitchen_items' => $kitchen_items
        ]);
    }

    public function print_kitchen(Request $request, $id){
        $order = Order::
        findOrFail($id);
        $request->merge([
            "table_id" => $order->table_id
        ]);
        $kitchen_items = $this->preparing_takeaway($request, $id);
        $kitchen_items = $kitchen_items['kitchen_items'];

        return response()->json([
            "kitchen_items" => $kitchen_items
        ]);
    }
    
    // kitchen_lang, brista_lang
    public function preparing_delivery($request, $id){
        $order = $this->order
        ->with("bundles")
        ->where('id', $id)
        ->first();
        $order_data = $this->takeaway_kitchen_format($order);
        $order_items = collect($order_data['order_data']);
        $kitchen_items = $order_data['kitchen_items'];
        $kitchen_order = collect($order_data['kitchen_order']);
    
        foreach ($kitchen_order as $key => $item) {
            $kitchen_items[$key] = [
                "id" => $kitchen_items[$key]->id,
                "name" => $kitchen_items[$key]->name,
                "type" => $kitchen_items[$key]?->type ?? null,
                "print_name" => $kitchen_items[$key]->print_name,
                "print_ip" => $kitchen_items[$key]->print_ip,
                "print_status" => $kitchen_items[$key]->print_status,
                "print_type" => $kitchen_items[$key]->print_type,
                "order" => $item,
                "order" => $item,
                "order_type" => $order->order_type,
            ];
            $order_kitchen =$this->kitchen_order
            ->create([
                'table_id' => $request->table_id,
                'kitchen_id' => $key,
                'order' => json_encode($item),
                'type' => $order->order_type,
                'order_id' => $order->id,
            ]); 
        }
        $kitchen_items = array_values($kitchen_items);
        foreach ($kitchen_items as $key => $value) {
            $items = collect($kitchen_items[$key]['order']);
            $peice_items = $items
            ->where("weight", 0)->sum("count");
            $weight_items = $items
            ->where("weight", 1)->count();
            
            $kitchen_items[$key]['order_count'] = $peice_items + $weight_items;
        }

        return [
            'success' => $order_items,
            'kitchen_items' => $kitchen_items,
        ];
    }

    public function preparing_takeaway($request, $id){
        $order = $this->order
        ->with("bundles")
        ->where('id', $id)
        ->first();  
        $order_kitchen = [];
        
        $order_data = $this->takeaway_kitchen_format($order);
        $order_items = collect($order_data['order_data']);
        $kitchen_items = $order_data['kitchen_items'];
        $kitchen_order = collect($order_data['kitchen_order']);
  
        foreach ($kitchen_order as $key => $item) {
            $order_kitchen[$key] = [
                "id" => $kitchen_items[$key]->id,
                "name" => $kitchen_items[$key]->name,
                "type" => $kitchen_items[$key]?->type ?? null,
                "print_name" => $kitchen_items[$key]->print_name,
                "print_ip" => $kitchen_items[$key]->print_ip,
                "print_status" => $kitchen_items[$key]->print_status,
                "print_type" => $kitchen_items[$key]->print_type,
                "order" => $item,
                "order_type" => $order->order_type,
            ];
            $kitchen_order = $this->kitchen_order
            ->create([
                'table_id' => $request->table_id,
                'kitchen_id' => $key,
                'order' => json_encode($item),
                'type' => $order->order_type,
                'order_id' => $order->id,
            ]);
            $this->kitechen_cart($item, $kitchen_order );
        }
        $order_kitchen = array_values($order_kitchen);
        foreach ($order_kitchen as $key => $value) {
            $items = collect($order_kitchen[$key]['order']);
            $peice_items = $items
            ->where("weight", 0)->sum("count");
            $weight_items = $items
            ->where("weight", 1)->count();
            
            $order_kitchen[$key]['order_count'] = $peice_items + $weight_items;
        }

        return [
            'success' => $order_items,
            'kitchen_items' => $order_kitchen,
        ];
    }

    public function transfer_order(Request $request){
        $validator = Validator::make($request->all(), [
            'cart_ids' => 'required|array',
            'cart_ids.*' => 'exists:order_carts,id',
            'table_id' => 'required|exists:cafe_tables,id'
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }

        $order_cart = $this->order_cart
        ->whereIn('id', $request->cart_ids)
        ->update([
            'table_id' => $request->table_id
        ]);
        $cafe_table = $this->cafe_table
        ->where('id', $request->table_id)
        ->update([
            'current_status' => 'not_available_with_order'
        ]);

        return response()->json([
            'success' => 'you transfer your table success',
            'status' => 'not_available_with_order',
        ]);
    } 

    public function order_void(Request $request){ 
        $validator = Validator::make($request->all(), [
            'cart_ids' => 'required|array',
            'cart_ids.*' => 'exists:order_carts,id',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        $order_cart = $this->order_cart
        ->whereIn('id', $request->cart_ids)
        ->where("prepration_status", "!=", "watting")
        ->first();
        $cashier_man = $this->cashier_man
        ->where('my_id', $request->manager_id)
        ->first();

        if(!empty($order_cart) && !auth()->user()->can_avoid){ 
            $validator = Validator::make($request->all(), [  
                'table_id' => 'required|exists:cafe_tables,id',
                'manager_id' => 'required',
                'manager_password' => 'required', 
            ]);
            if ($validator->fails()) { // if Validate Make Error Return Message Error
                return response()->json([
                    'errors' => $validator->errors(),
                ],400);
            } 
            if(empty($cashier_man) || !password_verify($request->input('manager_password'), $cashier_man->password)){
                return response()->json([
                    'errors' => 'id or password is wrong'
                ], 400);
            }
            if(!$cashier_man->void_order){
                return response()->json([
                    'errors' => "You don't have this premission"
                ], 400);
            } 
        }
 
        $order_cart = $this->order_cart
        ->whereIn('id', $request->cart_ids)
        ->delete();
        $order_cart = $this->order_cart
        ->where('table_id', $request->table_id)
        ->first();
        if(empty($order_cart)){ 
            $cafe_table = $this->cafe_table
            ->where('id', $request->table_id)
            ->update([
                'current_status' => 'not_available_pre_order'
            ]);
        }

        return response()->json([
            'success' => 'you void order success'
        ]);
    }

    public function discount_module(Request $request){
        $validator = Validator::make($request->all(), [
            'branch_id' => 'required|exists:branches,id',
            'type' => 'required|in:web,app',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }

        $discount_module = $this->discount_module
        ->with('module')
        ->whereHas("module", function($query) use($request){
            $query->where("branch_id", $request->branch_id)
            ->whereIn("type", [$request->type, "all"]);
        })
        ->where("status", 1)
        ->first();
        if(empty($discount_module)){
            return response()->json([
                "discount" => 0,
                "module" => null,
            ]);
        }

        return response()->json([
            "discount" => $discount_module->discount,
            "module" => $discount_module?->module?->select("module", "type"),
        ]);
    }

    public function tax_module(Request $request){
        $validator = Validator::make($request->all(), [
            'branch_id' => 'required|exists:branches,id',
            'type' => 'required|in:web,app',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }

        $tax_module = $this->tax_module
        ->with('module')
        ->whereHas("module", function($query) use($request){
            $query->where("branch_id", $request->branch_id)
            ->whereIn("type", [$request->type, "all"]);
        })
        ->where("status", 1)
        ->first();
        if(empty($tax_module)){
            return response()->json([
                "tax" => 0,
                "module" => null,
            ]);
        }

        return response()->json([
            "tax" => $tax_module->tax,
            "module" => $tax_module?->module?->select("module", "type"),
        ]);
    }

    public function view_user_order(Request $request){
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|exists:users,id',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }

        $orders = $this->order
        ->where("user_id", $request->user_id)
        ->where("pos", 1)
        ->where("order_type", "delivery")
        ->orderByDesc("created_at")
        ->limit(3)
        ->get()
        ->map(function($item, $key){
            return [
                "id" => $item->order_number ?? ($item->id - app("first_order_today")),
                "amount" => $item->amount,
                "total_discount" => $item->total_discount,
                "coupon_discount" => $item->coupon_discount, 
                'order_number' => $key + 1,
                "order_details" => $item->order_details,
                "date" => $item->created_at->format("Y-m-d"),
                "time" => $item->created_at->format("H:i:s"),
            ];
        });

        return response()->json([
            "orders" => $orders
        ]);
    }

    public function finantion_validation($request){
        $financial_ids = array_column($request->financials ?? [], 'id');
        $financial_account = $this->financial_account
        ->whereIn("id", $financial_ids)
        ->get();
        foreach ($financial_account as $item) { 
            $result = array_filter($request->financials, function($element) use($item) {
                return $element['id'] == $item->id;
            }); 
            $result = reset($result);
            if($item->description_status){
                if (!isset($result['description'])) {
                    return [
                        "errors" => 'Description is required at financial ' . $item->name
                    ];
                }
                if (!isset($result['transition_id'])) {
                    return [
                        "errors" => 'transition_id is required at financial ' . $item->name
                    ];
                }
            }
        }

        return ["success" => true];
    }
    

    public function certificate_sign(Request $request)
    {
        // 1. بناخد الداتا اللي جاية من الرياكت (من اللينك)
        $toSign = $request->input('request');;

        if (!$toSign) {
            return response('No data to sign.', 400)->header('Content-Type', 'text/plain');
        }

        // 2. بنحدد مكان المفتاح السري بتاعنا
        $keyPath = 'qz/private-key.pem'; // المسار اللي جوه storage/app/

        try {
            if (!Storage::disk('public')->exists($keyPath)) {
                // اتأكد إن الملف موجود
                return response('Private key not found.', 500)->header('Content-Type', 'text/plain');
            }

            // 3. بنقرأ محتويات المفتاح السري
            $privateKeyContents = Storage::disk('public')->get($keyPath);
            $privateKey = openssl_get_privatekey($privateKeyContents);

            if ($privateKey === false) {
                return response('Could not read private key.', 500)->header('Content-Type', 'text/plain');
            }

            $signature = null;

            // 4. بنعمل التوقيع! بنستخدم المفتاح السري عشان نوقّع على الداتا
            //    ده الـ algorithm. لازم نتأكد إنه SHA512
            openssl_sign($toSign, $signature, $privateKey, OPENSSL_ALGO_SHA512);

            // 5. بنمسح المفتاح من الـ memory عشان الأمان
            openssl_free_key($privateKey);

            if ($signature) {
                // 6. بنرجع التوقيع (متشفّر) للرياكت
                //    مهم جدا نرجعه كـ text/plain مش JSON
                return response(base64_encode($signature), 200)
                          ->header('Content-Type', 'text/plain');
            }

            return response('Failed to generate signature.', 500)->header('Content-Type', 'text/plain');

        } catch (\Exception $e) {
            // لو حصل أي ايرور، رجعه
            return response($e->getMessage(), 500)->header('Content-Type', 'text/plain');
        }
    }

    public function checkout_data($request){ 
        $products = [];
        $locale = Setting::
        where("name", "cashier_lang")
        ->first()?->setting ?? 'en';
        foreach ($request->products as $item) {
            $addons = [];
            $extras_items = [];
            $excludes_items = [];
            $variation_item = [];
            if(isset($item['addons'])){
                foreach ($item['addons'] as $element) {
                    $count = $element['count'];
                    $addon_name = $this->addons
                    ->where('id', $element['addon_id'])
                    ->with('translations')
                    ->first();
                    $addon_name = $addon_name?->translations
                    ->where("locale", $locale)
                    ->where("key", $addon_name->name)
                    ->first()?->value ?? $addon_name->name;
                    $price = $element['price'];
                    $total = $count * $price;
                    $addons[] = [
                        'count' => $count,
                        'price' => $price,
                        'name' => $addon_name,
                        'total' => $total,
                    ];
                }
            }
            if (isset($item['extra_id'])) {
                $extra = $this->extras
                ->whereIn("id", $item['extra_id'])
                ->with("translations")
                ->get();
                foreach ($extra as $key => $value) { 
                    $name = $value?->translations
                    ->where("locale", $locale)
                    ->where("key", $value->name)
                    ->first()?->value ?? $value->name;
                    $extras_items[] = [
                        "id" => $value->id,
                        "name" => $name,
                    ];
                }
            }
            if (isset($item['exclude_id'])) {
                $exclude = $this->excludes
                ->whereIn("id", $item['exclude_id'])
                ->with("translations")
                ->get();
                foreach ($exclude as $key => $value) {
                    $name = $value?->translations
                    ->where("locale", $locale)
                    ->where("key", $value->name)
                    ->first()?->value ?? $value->name;
                    $excludes_items[] = [
                        "id" => $value->id,
                        "name" => $name,
                    ];
                }
            } 
            if (isset($item['variation'])) {
                foreach ($item['variation'] as $variation) {
                    $variation_element = $this->variation
                    ->where('id', $variation['variation_id'])
                    ->with('translations')
                    ->first();
                    $variation_element = $variation_element
                    ?->translations
                    ?->where('locale', $locale)
                    ?->first()?->value ?? $variation_element?->name ?? null;
                    $options = $this->options
                    ->whereIn('id', $variation['option_id'])
                    ->with('translations')
                    ->get();
                    $option_items = [];
                    foreach ($options as $value) {
                        $option_items[] = $value
                        ?->translations
                        ?->where('locale', $locale)
                        ?->first()?->value ?? $value?->name ?? null;
                    }
                    $variation_item[] = [
                        'variation' => $variation_element,
                        'options' => $option_items,
                    ]; 
                }
            } 

            $count = $item['count'];
            $price = $item['price'];
            $name = $this->products
            ->where('id', $item['product_id'])
            ->with('translations')
            ->first();
            $name = $name?->translations
            ->where("locale", $locale)
            ->where("key", $name->name)
            ->first()?->value ?? $name->name;
            $total = $count * $price;
            $products[] = [
                'count' => $count,
                'price' => $price,
                'note' => $item['note'],
                'name' => $name,
                'total' => $total,
                "addons" => $addons,
                "extras" => $extras_items,
                "excludes" => $excludes_items,
                "variations" => $variation_item,
            ];
        }

        return $products;
    }

    public function get_financial($request, $locale){
        $financial_account = $request->financials ?? []; 
        
        $ids = array_column($financial_account, 'id');
        $amounts = array_column($financial_account, 'amount');
        $financial_account = $this->financial_account
        ->whereIn("id", $ids) 
        ->get()
        ->values()
        ->map(function($item, $key) use($amounts){
            return [ 
                "name" => $item->name,
                "amount" => $amounts[$key],
            ];
        });
            // $name = $financial_account->translations
            // ->where("locale", $locale)
            // ->where("key", $financial_account->name)
            // ->first()?->value ??  
         return $financial_account;
    }

    public function module_financial($due_module, $module_id){
        
        $group_products = $this->group_products
        ->where("id", $module_id)
        ->first();
        if($due_module > 0 && (!$group_products || !$group_products->due)){
            return [
                "errors" => "Group Module can not be due",
                "success" => false,
            ];
        }
        $group_products->increment("balance", $due_module);
        return [ 
            "success" => true,
        ];
    }

    public function free_discount($amount){
        if(!auth()->user()->free_discount){
            return [
                "errors" => "You Do not have this premission on free discount",
                "success" => false,
            ];
        }
        $max_discount_order = $this->settings
        ->where("name", 'max_discount_order')
        ->first()?->setting ?? 0;
        $max_discount_shift = $this->settings
        ->where("name", 'max_discount_shift')
        ->first()?->setting ?? 0;
        $max_discount_order = floatval($max_discount_order);
        $max_discount_shift = floatval($max_discount_shift);
        $my_shift_discount = CashierShift::
        where("shift", auth()->user()->shift_number)
        ->where("cashier_man_id", auth()->user()->id)
        ->first()?->free_discount;
        if(!is_numeric($my_shift_discount) && empty($my_shift_discount)){
            return [
                "errors" => "You Out of the shift",
                "success" => false,
            ];
        }
        CashierShift::
        where("shift", auth()->user()->shift_number)
        ->where("cashier_man_id", auth()->user()->id)
        ->increment("free_discount", $amount);
        $my_shift_discount += $amount;
        if($max_discount_order < $amount || $max_discount_shift < $my_shift_discount){
            $emails = DiscountEmail::
            pluck("email");
            foreach ($emails as $key => $item) {
                Mail::to($item)->send(
                    new CashierLimitExceeded(auth()->user()->user_name, $my_shift_discount, $amount)
                );
            }
        }

        return [
            "success" => true
        ];
    }

    public function order_num_today($id){ 
        $increment = $id - app("first_order_today");
        $cashier_man_id = auth()->user() ? auth()->user()->id : null;
        
        if ($cashier_man_id) {
            return intval($cashier_man_id . $increment);
        }
        
        return $increment;
    }

    public function is_repeated_order($request){
        if ($request->repeated) {
            return false;
        }

        if (!empty($request->client_order_token)) {
            return Order::where('client_order_token', $request->client_order_token)->exists();
        }

        return false;
    }

    public function last_order($amount, $total_tax, $total_discount){
        $order = Order::
        orderByDesc("created_at")
        ->first();
        if(auth()->user()->id == $order?->cashier_man_id &&
        $amount == $order?->amount && $total_tax == $order->total_tax
        && $total_discount == $order->total_discount
        &&  now()->lessThanOrEqualTo(
        Carbon::parse($order?->created_at ?? '1999-05-05')->addMinutes(1))){
            return true;
        }
        return false;
    }

    public function print_takeaway_order(TakawayRequest $request){
        if($this->is_repeated_order($request)){
            return response()->json([
                "errors" => "order is repeated"
            ], 400);
        }
        if(!empty($request?->service_fees_id)){
            $service_fees = ServiceFees::
            where("id", $request?->service_fees_id)
            ->first(); 
        } 
        if(!$request->service_fees){
            if(empty($request?->service_fees_id)){
                $service_fees = ServiceFees::
                where("module", "pos")
                ->whereHas("branches", function($query){
                    $query->where("branches.id", auth()->user()->branch_id);
                })
                ->first();
            }
            else{ 
                $service_fees = ServiceFees::
                where("id", $request?->service_fees_id)
                ->first();
            }
            $service_amount = $service_fees?->amount ?? 0;
            if($request->type == "precentage"){
                $service_amount = $service_amount * $request->amount / 100;
            } 
            
            $request->merge([
                'service_fees' => $service_amount, 
            ]);
        }
        $activeShift = app(ShiftService::class)->resolveActiveShiftNumber($request->user());
        if (!$activeShift) {
            return response()->json([
                'errors' => 'You must open a shift first',
            ], 400);
        }
        $request->merge([  
            'branch_id' => $request->user()->branch_id,
            'order_type' => 'take_away',
            'cashier_man_id' =>$request->user()->id,
            'shift' => $activeShift,
            'pos' => 1,
            'status' => 1,
            'take_away_status' => 'preparing',
        ]);
        if(!$request->user()->take_away){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        } 
        
        $type = "تيك اواى";
        $caheir_name = $request->user()->user_name;
        $address = Branch::where("id", $request->user()->branch_id)
        ->first()?->address;
        //_________________________________
         
        // _________________________________
  
        $reaturant_name = $this->company_info
        ->first()?->name; 

        return response()->json([ 
            "success" => $this->checkout_data($request),
            "service_fees_title" => $service_fees?->title ?? null, 
            'order_note' => $request->notes ?? null,
            "kitchen_items" => [],  
            'order_number' => null, 
            'new' => null, 
            'type' => $type,
            'caheir_name' => $caheir_name,
            "subtotal" => $request->amount,
            'address' => $address,
            'financials' => [],
            'reaturant_name' => $reaturant_name,
            'date' => now(),
            "module_order_number" => $request->module_order_number ?? null,
            "service_fees" => $request->service_fees ?? null,
            "total_tax" => $request->total_tax ?? 0,
            "total_discount" => $request->total_discount ?? 0,
            "print_type" => $request->user()?->cashier?->print_type ?? null,
        ]);
    }

    public function free_discount_check(Request $request){ 
        $validator = Validator::make($request->all(), [
            'password' => 'required', 
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        
        if(!$request->user()->free_discount){
            return response()->json([
                'errors' => "You don't have perimission to make discount"
            ], 400);
        }
        if (!$request->password || 
        !password_verify($request->input('password'), $request->user()->password)) {
            return response()->json([
                'errors' => 'Password is wrong'
            ], 400);
        } 

        return response()->json([
            "success" => "You have this premission"
        ]);
    }

    public function take_away_dine_in(DineinItemRequest $request){
        // /cashier/take_away_dine_in
        // Keys
        // amount, total_tax, total_discount, table_id
        // notes
        // products[{product_id, addons[{addon_id, count}], exclude_id[], extra_id[], 
        // variation[{variation_id, option_id[]}], count}]
  
        $validator = Validator::make($request->all(), [
            'table_id' => 'required|exists:cafe_tables,id',
        ]);
        if ($validator->fails()) { // if Validate Make Error Return Message Error
            return response()->json([
                'errors' => $validator->errors(),
            ],400);
        }
        if(!$request->user()->dine_in){
            return response()->json([
                "errors" => "You do not have this premission"
            ], 400);
        }
        $activeShift = app(ShiftService::class)->resolveActiveShiftNumber($request->user());
        if (!$activeShift) {
            return response()->json([
                'errors' => 'You must open a shift first',
            ], 400);
        }
        $request->merge([
            'branch_id' => $request->user()->branch_id,
            'user_id' => 'empty',
            'order_type' => 'dine_in',
            'cashier_man_id' =>$request->user()->id,
            'shift' => $activeShift,
        ]);
        $order = $this->make_order_multi_cart($request);
        if (isset($order['errors']) && !empty($order['errors'])) {
            return response()->json($order, 400);
        }
        $this->cafe_table
        ->where('id', $request->table_id)
        ->update([
            'current_status' => 'not_available_with_order'
        ]); 
        return response()->json([ 
            "cart_id" => $order['payment']
        ]);
    }

    public function checkout_data_items(Request $request){
        $company_info = $this->company_info
        ->first();
        if(empty($company_info)){
            return response()->json([
                "errors" => "company_info not found"
            ], 400);
        }
        $kitchen_lang = Setting::
        where("name", "kitchen_lang")
        ->first();
        if (empty($kitchen_lang)) {
            $kitchen_lang = Setting::
            create([
                'name' => 'kitchen_lang',
                'setting' => 'ar',
            ]);
        }
        $brista_lang = Setting::
        where("name", "brista_lang")
        ->first();
        if (empty($brista_lang)) {
            $brista_lang = Setting::
            create([
                'name' => 'brista_lang',
                'setting' => 'ar',
            ]);
        }
        $cashier_lang = Setting::
        where("name", "cashier_lang")
        ->first();
        if (empty($cashier_lang)) {
            $cashier_lang = Setting::
            create([
                'name' => 'cashier_lang',
                'setting' => 'ar',
            ]);
        }
        $preparation_lang = Setting::
        where("name", "preparation_lang")
        ->first();
        if (empty($preparation_lang)) {
            $preparation_lang = Setting::
            create([
                'name' => 'preparation_lang',
                'setting' => 'ar',
            ]);
        } 

        return response()->json([
            "logo_link" => $company_info->logo_link,
            "name" => $company_info->name,
            "kitchen_lang" => $kitchen_lang->setting,
            "brista_lang" => $brista_lang->setting,
            "cashier_lang" => $cashier_lang->setting,
            "preparation_lang" => $preparation_lang->setting,
        ]);
    }

    public function users_list(Request $request){
        $validator = Validator::make($request->all(), [
            'search' => 'sometimes|nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors(),
            ], 400);
        }

        $search = $request->input('search');

        $users = User::select("id", "f_name", "l_name", "phone", "phone_2")
            ->where("status", 1)
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->whereRaw("CONCAT(f_name, ' ', l_name) LIKE ?", ["%{$search}%"])
                    ->orWhere('phone', 'LIKE', "%{$search}%")
                    ->orWhere('phone_2', 'LIKE', "%{$search}%");
                });
            })
            ->paginate(10)
            ->through(function ($item) {
                return [
                    "id"      => $item->id,
                    "f_name"  => $item->f_name,
                    "l_name"  => $item->l_name,
                    "phone"   => $item->phone,
                    "phone_2" => $item->phone_2,
                ];
            });

        return response()->json($users);
    }

    public function check_void_permission(Request $request){ 
        return response()->json([
            "can_void" => $request->user()->can_avoid
        ]);
    }
} 