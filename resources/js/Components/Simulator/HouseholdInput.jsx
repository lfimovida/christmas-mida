import React, { useState, useEffect } from "react";
import TextInput from "@/Components/TextInput";
import { IoChevronDown } from "react-icons/io5";
import NumberInput from "../NumberInput";
import { IoIosAddCircleOutline } from "react-icons/io";
import { IoIosRemoveCircleOutline } from "react-icons/io";

import FamilyRelationshipSelector from "./FamilyRelationshipSelector";
import InputError from "../InputError";

export default function HouseholdInput({
    index,
    familyRelationships,
    onAddClicked,
    onSubClicked,
    showSubButton,
    showAddButton = true,
    onChange,
    errors,
}) {
    const [age, setAge] = useState("");
    const [familyRelationship, setFamilyRelationship] = useState("");

    const isAddEnabled = age && familyRelationship;

    const filteredRelationships = familyRelationships.filter(
        (item) => item.name !== "Tomador" && item.name !== "Nenhum"
    );

    useEffect(() => {
        onChange(index, {
            age,
            relationship: familyRelationship,
        });
    }, [age, familyRelationship]);

    return (
        <div className="w-full flex bg-white rounded-2xl mb-5">
            <div className="pl-8 w-1/4 relative rounded-2xl">
                <NumberInput
                    value={age}
                    onChange={(e) => setAge(e.target.value)}
                    className={`text-center font-semibold bg-neutral-50 text-primary p-4 uppercase placeholder:text-primary placeholder:font-light`}
                    placeholder={"IDADE"}
                    errorPositionBottom
                ></NumberInput>
                {errors?.age && <InputError message={errors.age} />}
            </div>
            <div className="pl-8 w-1/4 relative rounded-2xl">
                <FamilyRelationshipSelector
                    familyRelationships={filteredRelationships}
                    onChange={(data) => setFamilyRelationship(data)}
                />
                {errors?.relationship && (
                    <InputError message={errors.relationship} />
                )}
            </div>

            {showAddButton && (
                <IoIosAddCircleOutline
                    onClick={isAddEnabled ? onAddClicked : undefined}
                    className={`inline-block ml-5 size-6 mt-4 text-primary transition-opacity duration-200 ${
                        isAddEnabled
                            ? "cursor-pointer opacity-100"
                            : "cursor-not-allowed opacity-40"
                    }`}
                />
            )}
            {showSubButton && (
                <IoIosRemoveCircleOutline
                    onClick={onSubClicked}
                    className={`inline-block cursor-pointer mt-4 size-6 ${
                        !showAddButton && "ml-5"
                    } text-primary`}
                />
            )}
        </div>
    );
}
