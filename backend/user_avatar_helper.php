<?php
function synk_default_user_avatar_path(): string
{
    return '/workspace-assets/student/profile-placeholder.svg';
}

function synk_resolve_user_avatar_url(?string $email, ?string $sessionAvatarUrl = null, int $size = 80): string
{
    return synk_default_user_avatar_path();
}