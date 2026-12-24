@extends('admin.layout')
@section('title','Verify employee')
@section('page_title','Verify employee identity')
@section('content')
<div class="card p-4 mx-auto" style="max-width:680px">
    <h4>{{ $review['mode']==='create' ? 'Create attendance employee' : 'Link this finger to an existing employee' }}</h4>
    <p>{{ $review['branch'] }} · Device badge <strong>{{ $review['source'] }}</strong> · Finger slot {{ $review['slot'] }}</p>
    <div class="alert alert-info">
        <strong>{{ $review['name'] }}</strong> · Attendance badge {{ $review['code'] }}
    </div>
    @if($review['mode']==='create')
        <p>This adds a permanent badge and name to the attendance directory. It does not create a ZenHR account. Other fingers with this badge will still need separate approvals.</p>
    @else
        <p>Only this fingerprint version will use the selected badge for delivery. The original device PIN and attendance history stay unchanged. Correct any wrong PIN on the source terminal separately.</p>
    @endif
    <form method="post" action="{{ route('admin.biometrics.confirmIdentity',$review['id']) }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <label class="d-block mb-3"><input type="checkbox" name="confirm" value="1" required>
            I verified this person's identity, badge and enrollment with the branch and HR.</label>
        <button type="submit" class="btn btn-primary">{{ $review['mode']==='create' ? 'Create employee' : 'Confirm link' }}</button>
        <a href="{{ route('admin.biometrics.new') }}" class="btn btn-outline-secondary">Cancel</a>
    </form>
    <p class="small text-muted mt-3 mb-0">This preview expires after 5 minutes. No device commands will be queued by this action.</p>
</div>
@endsection
