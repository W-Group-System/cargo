<?php

namespace App\Http\Controllers;
use App\Cargo;
use App\CargoStatus;
use App\Classes\OrderClass;
use App\Order;
use App\ProcessedOrders;
use App\ShipmentStatus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CargoController extends Controller
{
    protected OrderClass $order;
    public function __construct(OrderClass $orderClass)
    {
        $this->order = $orderClass;
    }
    public function index(Request $request)
    {
        $data = array();
        $data['canCreate'] = $request->create;
        $data['canUpdate'] = $request->update;
        $data['canDelete'] = $request->delete;
        
        $data['ActiveModule'] = 'Cargo Management';
        $data['CargoStatusArr'] = CargoStatus::where('status', 'A')->pluck('description', 'code');

        return view('cargo.index',$data);
    }

    public function CargoList(Request $request){
        $response = [
            "isSuccess"=>false,
            "message"=>"Failed to retrieve information.",
            "total"=>0,
            "page"=>1,
            "data"=>null
        ];
        try {
            $page = $request->page ?? 1;
            $limit = $request->limit ?? 10;
            $orderColumn = $request->input('order_column');
            $orderDir = $request->input('order_dir', 'asc');

            $sortableColumns = [
                0 => 'CargoStatus',
                1 => 'CardCode',
                2 => 'CardName',
                3 => 'AvailabilityDate',
                4 => 'cbw_doc_status',
                5 => 'log_updates',
                6 => 'SapServer'
            ];

            $ordersList = ProcessedOrders::with(['CargoStatus'])
            ->select(
                "SapServer",
                "CardCode",
                "CardName",
                "MinDocDate",
                "AvailabilityDate",
                "PickupDate",
                "CargoStatus",
                "OrderStatus",
                "ShipmentStatus",
                "is_coload",
                "coloaded_by",
                "coload_order",
                "cargo_posting_date",
                "cbw_doc_status",
                "log_updates",
                DB::raw("DATE_FORMAT(created_at, '%Y-%m-%d') as formatted_created_at")
            )
            // commented this to show all orders including the loaded
            ->whereRaw("COALESCE(CargoStatus,'') <> 'L'");

            if (isset($request->id) && !empty($request->id)) {
                $ordersList = $ordersList->where("id",$request->id);
            }

            if (isset($request->search) && !empty(isset($request->search))) {
                $search = $request->search;
                $ordersList = $ordersList->where(function ($query) use ($search) {
                    $query->where('CardCode', 'LIKE', "%{$search}%")
                        ->orWhere('CardName', 'LIKE', "%{$search}%")
                        ->orWhere('SapServer', 'LIKE', "%{$search}%")
                        ->orWhere('AvailabilityDate', 'LIKE', "%{$search}%")
                        ->orWhere('cbw_doc_status', 'LIKE', "%{$search}%")
                        // search related coloaded_by field in processed_orders table
                        ->orWhereIn('id', function ($coLoadQuery) use ($search) {
                            $coLoadQuery->select('coloaded_by')
                                ->from('processed_orders')
                                ->where('is_coload', '1')
                                ->whereNotNull('coloaded_by')
                                ->where('CardCode', 'LIKE', "%{$search}%");
                        });
                });
            }

            if (isset($request->status) && !empty(isset($request->status))) {
                $status = $request->status;
                $ordersList = $ordersList->where("CargoStatus",$status);
            }

            if (isset($request->warehouse) && !empty(isset($request->warehouse))) {
                $warehouse = $request->warehouse;
                $ordersList = $ordersList->where("SapServer",$warehouse);
            }

            if ($request->filled('start_date') && $request->filled('end_date')) {
                $start = Carbon::parse($request->start_date)->startOfDay();
                $end   = Carbon::parse($request->end_date)->endOfDay();
                $ordersList->whereBetween('created_at', [$start, $end]);
            }
            $ordersList = $ordersList->where("is_coload",null);

            $totalCount = (clone $ordersList)->count();

            if (array_key_exists($orderColumn, $sortableColumns)) {
                $ordersList->orderBy(
                    $sortableColumns[$orderColumn],
                    $orderDir === 'desc' ? 'desc' : 'asc'
                );
            } else {
                // Default sorting
                $ordersList->orderBy('id', 'desc');
            }

            $ordersList = $ordersList
                ->skip(($page - 1) * $limit)
                ->take($limit)
                ->get();
            $response["isSuccess"] = true;
            $response["message"] = "Successfully retrieved information.";
            $response["total"] = $totalCount;
            $response["data"] = $ordersList;
        } catch (\Throwable $th) {
            Log::error("ERROR IN GETTING CARGO LIST: ".$th);
        }
        
        return $response;
    }

    // Function to get the processed order details based on buyers code and so number
    public function GetProcessedOrderDetails(Request $request){
        $response = [
            "isSuccess"=>false,
            "message"=>"Failed to retrieve information.",
            "availabilityDate" => null,
            "pickupDate" => null,
            "logUpdates" => null,
            "schedulePickup" => null,
            "status" => null,
            "total"=>0,
            "page"=>1,
            "data"=>null
        ];
        $isSuccess = false;

        try {
            $page = $request->page ?? 1;
            $limit = $request->limit ?? 10;
            $buyersCode = $request->buyersCode??"";
            $soNo = $request->soNo??"";
            if (!empty($buyersCode)) {
                $ordersList = Order::with(['OrderItemList'])->where("CardCode",$buyersCode);
                if (!empty($soNo)) {
                    $ordersList = $ordersList->where("DocNum",$soNo);
                }
                $totalCount = (clone $ordersList)->count();
                $ordersList = $ordersList->orderBy("id","desc")
                    ->skip(($page - 1) * $limit)
                    ->take($limit)
                    ->get();

                $processedOrderData = ProcessedOrders::where("CardCode",$buyersCode)->first();
                if (!empty($processedOrderData)) {
                    $response["availabilityDate"] = $processedOrderData->AvailabilityDate;
                    $response["pickupDate"] = $processedOrderData->PickupDate;
                    $response["logUpdates"] = $processedOrderData->log_updates;
                    $response["schedulePickup"] = $processedOrderData->schedule_pickup;
                    $response["status"] = $processedOrderData->CargoStatus;
                    $response["cbwDocStatus"] = $processedOrderData->cbw_doc_status;
                    $coloadSoNumberArr = [];
                    $coloadList = Order::from('orders as o')->select('o.CardCode','o.DocNum')
                                ->leftJoin('processed_orders as po','po.id','=','o.process_order_id')
                                ->where('po.is_coload','1')
                                ->where('po.coloaded_by',$processedOrderData->id)
                                ->orderBy('po.coload_order','asc')
                                ->get()
                                ->map(function($order) use(&$coloadSoNumberArr){
                                    $coloadSoNumberArr[$order->CardCode][] = $order->DocNum;
                                    return $coloadSoNumberArr;
                                });
                    $response["coloads"] = $coloadSoNumberArr;
                }

                $isSuccess = true;
                $response["isSuccess"] = $isSuccess;
                $response["message"] = "Successfully retrieved information.";
                $response["total"] = $totalCount;
                $response["data"] = $ordersList;
            }
        } catch (\Throwable $th) {
            Log::error("ERROR IN GETTING ORDER DETAILS: ".$th->getMessage());
        }

        if ($isSuccess) {
            return response()->json($response,200);
        }else{
            return response()->json($response,400);
        }
    }
    // End

    // Function to update the processed order details based on buyers code and so number
    public function UpdateProcessedOrderDetails(Request $request){

        $response = [
            "isSuccess"=>false,
            "message"=>"Failed to update information."
        ];
        $isSuccess = false;

        try {
            $buyersCode = $request->buyersCode??"";
            $availabilityDate = $request->availabilityDate??null;
            $pickupDate = $request->pickupDate??null;
            // Phase 2: Log Updates and Schedule Pickup fields
            $logUpdates = $request->input('logUpdates') ?: null;
            $schedulePickup = $request->input('schedulePickup') ?: null;
            // End
            $status = $request->status??null;
            $coloads = json_decode($request->coloads, true);
            $removedColoadsArr = json_decode($request->removedColoads);
            $cbwStatus = $request->cbwDocStatus??null;
            $dateLoaded = null;
            if ($status == "L") {
                if ($availabilityDate == null || $pickupDate == null || $cbwStatus == null) {
                    $response = [
                        "isSuccess"=>false,
                        "message"=>"All fields are required for loaded status."
                    ];   
                    return  response()->json($response,400);
                }
                $dateLoaded = Carbon::now();
            }

            if (!empty($buyersCode)) {
                $processedOrderData = ProcessedOrders::where("CardCode",$buyersCode)->first();
                $processedOrderDataPostingDate = null;
                if (!empty($processedOrderData->cargo_posting_date)) {
                    $processedOrderDataPostingDate = $processedOrderData->cargo_posting_date;
                }elseif ($availabilityDate != null && $pickupDate != null) {
                    $processedOrderDataPostingDate = Carbon::now();
                }

                if (!empty($processedOrderData)) {
                    $sapServer = $processedOrderData->SapServer;
                    $processedOrderId = $processedOrderData->id;
                    $orderStatus = (!empty($coloads) && count(array_keys($coloads)) > 0?'BL':'S');
                    $processedOrderData = $processedOrderData->update(
                        [
                            "AvailabilityDate"=>$availabilityDate,
                            "PickupDate"=>$pickupDate,
                            "log_updates"=>$logUpdates,
                            "schedule_pickup"=>$schedulePickup,
                            "CargoStatus"=>$status,
                            "OrderStatus"=>$orderStatus,
                            "cargo_posting_date"=>$processedOrderDataPostingDate,
                            "cbw_doc_status"=>$cbwStatus,
                            "date_loaded" => $dateLoaded
                        ]);
                    $order = 1;
                    foreach ($coloads as $key => $value) {
                        $processedOrderColoadDataExistence = ProcessedOrders::where("CardCode",$key)->first();
                        if (!empty($processedOrderColoadDataExistence)) {
                            $updateProcessedOrderColoadDataExistence = $processedOrderColoadDataExistence->where("CardCode",$key)->update(["is_coload"=>1,"coloaded_by"=>$processedOrderId,"coload_order"=>$order,"OrderStatus"=>"CL"]);
                        }else{
                            //Order_items SaveCoload function is called to save the coloaded order and its items 
                            // This function is defined in the OrderClass.php file
                            $saveCoLoad = $this->order->SaveCoload($key,$sapServer,$processedOrderId,$order);
                        }
                        $order++;
                    }

                    if (count($removedColoadsArr) > 0) {
                        $deleteCoLoads = ProcessedOrders::whereIn("CardCode",$removedColoadsArr)->where("is_coload","1")->where("coloaded_by",$processedOrderId)->delete();
                    }
                }

                $isSuccess = true;
                $response = [
                    "isSuccess"=>true,
                    "message"=>"Information updated successfully."
                ];
            }
        } catch (\Exception $th) {
            Log::error("ERROR IN UPDATING CARGO DETAILS: ".$th->getMessage());
            dd("CONTROLLER: ".$th->getMessage());
        }

        if ($isSuccess) {
            return response()->json($response,200);
        }else{
            return response()->json($response,400);
        }
    }
    // End

    public function GetBuyersCodeDetails(Request $request){
        $response = [
            "isSuccess"=>false,
            "message"=>"Failed to retrieve information.",
            "data"=>[]
        ];
        $isSuccess = false;
        $data = [];

        $cardCode = $request->buyersCode??"";
        $sapServer = $request->sapServer??"";

        try {
            $data = [$cardCode=>[]];
            $buyersCodeDetails = $this->order->SapOrderList($cardCode,$sapServer,"","");
            if($buyersCodeDetails["isSuccess"]){
                $details = $buyersCodeDetails["data"];                
                foreach ($details as $key => $value) {
                    $data[$cardCode][] = $value->DocNum;
                }
                $isSuccess = true;
                $response["isSuccess"] = $isSuccess;
                $response["message"] = "Successfully retrieved information.";
                $response["data"] = $data;
            }

        } catch (\Throwable $th) {
            Log::error("ERROR IN GETTING BUYERS CODE DETAILS: ".$th->getMessage());
        }

        if ($isSuccess) {
            return response()->json($response,200);
        }else{
            return response()->json($response,400);
        }
    }
}
