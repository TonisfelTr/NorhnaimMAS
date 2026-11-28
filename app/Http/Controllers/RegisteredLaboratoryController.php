<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\LabParameter;
use App\Models\LabResearch;
use App\Services\RegisteredLaboratoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RegisteredLaboratoryController extends Controller
{
    private function scope(Request $request, RegisteredLaboratoryAccess $access, bool $lock = false): Builder
    {
        $ids = $access->ids($request->user(),$lock);
        abort_if($ids === [], 403);
        // Never infer ownership from a doctor's current clinic or a NULL laboratory_id.
        return LabResearch::query()->whereIn('laboratory_id', $ids);
    }

    public function index(Request $request, RegisteredLaboratoryAccess $access)
    {
        return DB::transaction(fn() => $this->renderIndex($request,$access),3);
    }

    private function renderIndex(Request $request, RegisteredLaboratoryAccess $access)
    {
        $data = $request->validate(['status'=>'nullable|in:ordered,processing,ready', 'q'=>'nullable|string|max:100']);
        $query = $this->scope($request, $access,true)->with(['patient:id,surname,name,patronym,birth_at']);
        if (!empty($data['status'])) $query->where('status',$data['status']);
        $search = trim($data['q'] ?? '');
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search) {
                if (ctype_digit($search) && strlen($search) < 19) $q->orWhere('id',(int)$search);
                $q->orWhereHas('patient',function (Builder $p) use ($search) {
                    foreach (preg_split('/\s+/u',$search,-1,PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                        $part = str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$part);
                        $p->where(fn(Builder $x) => $x->where('surname','ilike','%'.$part.'%')->orWhere('name','ilike','%'.$part.'%')->orWhere('patronym','ilike','%'.$part.'%'));
                    }
                });
            });
        }
        $items = $query->orderByDesc('created_at')->paginate(25)->withQueryString();
        $laboratories = DB::table('laboratories')->whereIn('id',$access->ids($request->user()))->pluck('name','id');
        return response()->view('registration.laboratory.index',compact('items','laboratories'))->header('Cache-Control','private, no-store');
    }

    public function edit(Request $request, int $research, RegisteredLaboratoryAccess $access)
    {
        return DB::transaction(fn() => $this->renderEdit($request,$research,$access),3);
    }

    private function renderEdit(Request $request, int $research, RegisteredLaboratoryAccess $access)
    {
        $item = $this->scope($request,$access,true)->with(['patient:id,surname,name,patronym,birth_at','results'])->findOrFail($research);
        $ids = collect((array)$item->parameters)->map(fn($id)=>(int)$id)->filter(fn($id)=>$id>0)->unique()->values();
        $params = LabParameter::whereIn('id',$ids)->get()->keyBy('id');
        $values = $item->results->keyBy('lab_parameter_id')->map(fn($row)=>(string)$row->value);
        return response()->view('registration.laboratory.edit',compact('item','ids','params','values'))->header('Cache-Control','private, no-store');
    }

    public function update(Request $request, int $research, RegisteredLaboratoryAccess $access)
    {
        // Authorization precedes validation, including for malformed foreign research requests.
        $this->scope($request,$access)->findOrFail($research);
        $data = $request->validate(['action'=>'required|in:draft,ready','results'=>'required|array|max:300','results.*'=>'nullable|string|max:255']);
        DB::transaction(function () use ($request,$research,$access,$data) {
            $item = $this->scope($request,$access,true)->lockForUpdate()->findOrFail($research);
            abort_unless(in_array($item->status,['ordered','processing'],true),409,'Исследование уже закрыто.');
            $allowed = collect((array)$item->parameters)->map(fn($id)=>(int)$id)->filter(fn($id)=>$id>0)->map(fn($id)=>(string)$id)->unique()->all();
            if ($allowed === []) throw ValidationException::withMessages(['results'=>'В исследовании нет назначенных показателей.']);
            $values = $data['results'];
            foreach ($values as $key=>$value) {
                if (!in_array((string)$key,$allowed,true)) throw ValidationException::withMessages(['results'=>'Показатель отсутствует в назначении.']);
            }
            if ($data['action'] === 'ready') {
                foreach ($allowed as $id) {
                    if (trim((string)($values[$id] ?? '')) === '') throw ValidationException::withMessages(['results'=>'Заполните все назначенные показатели.']);
                }
            }
            foreach ($values as $key=>$value) {
                $value = trim((string)$value);
                if ($value === '') continue;
                $row = $item->results()->where('lab_parameter_id',(int)$key)->first();
                if ($row) { $row->value = $value; $row->save(); }
                else $item->results()->create(['patient_id'=>$item->patient_id,'lab_parameter_id'=>(int)$key,'value'=>$value]);
            }
            $item->status = $data['action'] === 'ready' ? 'ready' : 'processing';
            if ($data['action'] === 'ready') $item->result_showed_at = null;
            $item->save();
        },3);
        return redirect()->route('registration.laboratory.index')->with('success',$data['action']==='ready'?'Результаты переданы врачу.':'Черновик сохранён.');
    }
}
