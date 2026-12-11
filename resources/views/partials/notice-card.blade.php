<div class="notice-card">
                <div class="header">
                    @if($institution && $institution->logo)
                        <img src="{{ public_path(str_replace(url('/'), '', $institution->logo)) }}" class="logo">
                    @else
                        <div style="width: 30px; height: 30px; background: #eee; border-radius: 50%; display: inline-block; line-height: 30px; font-size: 6px;">Logo</div>
                    @endif
                    <div class="institution-name">{{ $institution->name ?? 'Institution' }}</div>
                    <div class="notice-label">{{ $fee_title && $fee_title !== 'all' ? strtoupper($fee_title) : 'PAYMENT NOTICE' }}</div>
                    <div class="fee-title">{{ $session_name }} - {{ $term }}</div>
                </div>

                <div class="info-section">
                    <table class="info-table">
                        <tr>
                            <td width="15%" style="text-align: center; vertical-align: middle;">
                                @php
                                    $avatarPath = $notice['student']->avatar;
                                    $avatarFullPath = $avatarPath ? public_path('storage/' . $avatarPath) : null;
                                @endphp
                                @if($avatarFullPath && file_exists($avatarFullPath))
                                    <img src="{{ $avatarFullPath }}" style="width: 45px; height: 45px; border-radius: 50%; object-fit: cover; border: 1px solid #ddd;">
                                @else
                                    <div style="width: 45px; height: 45px; border-radius: 50%; background: #eee; display: inline-flex; align-items: center; justify-content: center; font-size: 18px; font-weight: bold; color: #666;">
                                        {{ strtoupper(substr($notice['student']->name, 0, 1)) }}
                                    </div>
                                @endif
                            </td>
                            <td width="40%">
                                <span class="info-label">Name:</span> {{ strtoupper($notice['student']->name) }}<br>
                                <span class="info-label">Reg No:</span> {{ $notice['student']->admission_number }}<br>
                                <span class="info-label">Class:</span> {{ $notice['student']->schoolClass->name ?? 'N/A' }}{{ $notice['student']->subClass?->name }}
                            </td>
                            <td width="45%">
                                <span class="info-label">Account No.:</span> <b>{{ $notice['student']->virtualAccount->account_number ?? 'N/A' }}</b><br>
                                <span class="info-label">Account Name:</span> {{ $notice['student']->virtualAccount->account_name ?? 'N/A' }}<br>
                                <span class="info-label">Bank Name:</span> {{ $notice['student']->virtualAccount->bank_name ?? 'N/A' }}
                            </td>
                        </tr>
                    </table>
                </div>

                <table class="fees-table">
                    <thead>
                        <tr>
                            <th width="20%">Session</th>
                            <th width="20%">Term</th>
                            <th>Fee Detail</th>
                            <th width="20%">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($notice['fees'] as $fee)
                            <tr @if(!empty($fee['is_carry_over'])) style="background: #fef2f2;" @endif>
                                <td>{{ $session_name }}</td>
                                <td>{{ $term }}</td>
                                <td>{{ $fee['title'] }}@if(!empty($fee['is_carry_over'])) (Carry Over)@endif</td>
                                <td><span class="currency">&#8358;</span>{{ number_format($fee['amount']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <div class="total-section">
                    <div class="amount-due">Amount Due : <span class="currency">&#8358;</span>{{ number_format($notice['total_due']) }}</div>
                    <div class="footer">
                        Powered by SACI ICT
                    </div>
                </div>
            </div>