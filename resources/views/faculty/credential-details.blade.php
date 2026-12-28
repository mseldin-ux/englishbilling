@if($upload->credential_level !== null || $upload->credential_affiliation !== null || $upload->credential_program !== null)
    <div class="faculty-credential-details">Credential level: {{ $upload->credential_level ?? 'Not provided' }}; Affiliation: {{ $upload->credential_affiliation ?? 'Not provided' }}; Program: {{ $upload->credential_program ?? 'Not provided' }}</div>
@endif
