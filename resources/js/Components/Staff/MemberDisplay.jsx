export default function MemberDisplay({ user, Avatar }) {
    return (
        <div>
            <div className="flex flex-col items-center">
                {Avatar}
                <span className="text-xs text-center text-wrap font-bold">{user.role}</span>
                <span className="text-xs">{user.name}</span>
            </div>
        </div>
    );
}
