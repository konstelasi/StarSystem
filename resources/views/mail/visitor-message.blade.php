A visitor sent a message through the contact form of {!! $siteName !!}.

Name: {!! $received->name !!}
Email: {!! $received->email !!}
Phone: {!! $received->phone ?? 'none given' !!}

{!! $received->message !!}

--
Reply to this email to answer. The message is also listed under Messages in the admin.
