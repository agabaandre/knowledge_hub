<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Repositories\AuthorsRepository;
use App\Repositories\PolicyRepository;

class PrivacyAdminController extends Controller
{
    private $policyRepo;

    public function __construct(PolicyRepository $policyRepo)
    {
        $this->policyRepo = $policyRepo;
    }

    public function index(Request $request){

        $data['policy'] = read_privacy_policy_markdown();
        return view('admin.policy.index',$data);
    }


    public function store(Request $request){

        // Write where the hub serves files from (hub files disk), not the
        // legacy storage/app/public location the reads never looked at.
        $dir = hub_storage_path('uploads/privacy');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $saved = file_put_contents($dir.'/privacy_policy.md', (string) $request->policy);

        if($saved):
            $data = ['message'=>'Policy updated successfully','status'=>'success','data'=>$saved];
        else:
            $data = ['message'=>'Operation failed, try again','status'=>'failure','data'=>$saved];   
        endif;

        if($request->ajax()){
            return response($data,200);
        }
        return back(200)->with($data);
    }
 
  
}
