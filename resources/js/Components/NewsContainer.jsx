import NewsCard from "@/Components/NewsCard";
import { FaChevronLeft } from "react-icons/fa";
import { FaChevronRight } from "react-icons/fa";

function NewsContainer({}) {
    return (
        <div className="flex justify-center">
            <div className="inline-flex justify-between space-x-6 items-center">
                <NewsCard />
                <NewsCard backgroundColor="lf-orange" />
                <div className="flex space-x-4 items-center">
                    <FaChevronLeft color="white" />
                    <NewsCard selected={true} />
                    <FaChevronRight color="white" />
                </div>
                <NewsCard backgroundColor="lf-orange" />
                <NewsCard />
            </div>
        </div>
    );
}

export default NewsContainer;
