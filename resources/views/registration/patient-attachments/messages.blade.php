@if(session('attachment_success'))
    <div class="nh-ap-message nh-ap-message-ok" role="status">{{ session('attachment_success') }}</div>
@endif
@if($errors->any())
    <div class="nh-ap-message nh-ap-message-error" role="alert">
        @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
    </div>
@endif
